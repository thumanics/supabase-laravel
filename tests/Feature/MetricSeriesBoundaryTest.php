<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetMetric;
use App\Models\Portfolio;
use App\Services\Metrics\MetricSeriesBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Pins the inclusiveness of a measurement range.
 *
 * `AssetMetric::measured_on` used to be cast as a bare `date`, which makes
 * Eloquent write `Y-m-d H:i:s`. MySQL's DATE column truncated it, SQLite kept
 * the string, and `whereBetween` then dropped the last day of every range —
 * under the test driver only. Two separate features silently worked around it
 * in their fixtures before it was found, so the boundary is pinned here rather
 * than left to each caller.
 */
class MetricSeriesBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function assetWithDailyProduction(array $days): Asset
    {
        $portfolio = Portfolio::factory()->create(['currency' => 'XOF']);

        $asset = Asset::factory()->create([
            'portfolio_id' => $portfolio->id,
            'status' => 'operational',
            'type' => 'solar',
        ]);

        foreach ($days as $day => $value) {
            AssetMetric::create([
                'asset_id' => $asset->id,
                'metric' => 'production',
                'measured_on' => $day,
                'value' => $value,
                'unit' => 'MWh',
                'source' => 'manual',
            ]);
        }

        return $asset;
    }

    public function test_a_range_includes_both_its_first_and_its_last_day(): void
    {
        $asset = $this->assetWithDailyProduction([
            '2026-06-01' => 10,
            '2026-06-15' => 20,
            '2026-06-30' => 40,
        ]);

        $series = app(MetricSeriesBuilder::class)->build(
            $asset,
            'production',
            'month',
            '2026-06-01',
            '2026-06-30'
        );

        // 10 + 20 + 40: dropping either boundary shows up immediately.
        $this->assertSame(70.0, (float) $series['totals']['value']);
    }

    public function test_the_closing_day_alone_is_enough_to_be_counted(): void
    {
        $asset = $this->assetWithDailyProduction(['2026-06-30' => 40]);

        $series = app(MetricSeriesBuilder::class)->build(
            $asset,
            'production',
            'day',
            '2026-06-28',
            '2026-06-30'
        );

        $this->assertSame(40.0, (float) $series['totals']['value']);

        $lastPoint = collect($series['points'])->firstWhere('period', '2026-06-30');
        $this->assertNotNull($lastPoint, 'The closing day must appear in the series.');
        $this->assertSame(40.0, (float) $lastPoint['value']);
    }

    public function test_the_stored_date_carries_no_time_component(): void
    {
        $asset = $this->assetWithDailyProduction(['2026-06-30' => 40]);

        // Read through the query builder, NOT Eloquent: an Eloquent read applies
        // the cast and hands back a date object whose string form carries a time,
        // which would make this assertion pass for the wrong reason.
        $raw = DB::table('asset_metrics')
            ->where('asset_id', $asset->id)
            ->value('measured_on');

        $this->assertSame(
            '2026-06-30',
            substr((string) $raw, 0, 10),
            'measured_on must be stored as a plain date.'
        );
        $this->assertStringNotContainsString(
            '00:00:00',
            (string) $raw,
            'A time component makes range queries engine-dependent.'
        );
    }
}
