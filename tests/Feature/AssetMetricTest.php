<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetMetric;
use App\Models\Portfolio;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Contract of the measurement series: the Orion `asset-metrics` resource and
 * the chart endpoint the dashboards draw from.
 *
 * The response shapes asserted here are consumed verbatim by the Angular app,
 * so the assertions double as the API specification.
 */
class AssetMetricTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
    }

    private function activeUser(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(),
            'otp_enabled' => false,
            'is_blocked' => false,
        ]);
    }

    private function member(): User
    {
        $user = $this->activeUser();
        $user->assignRole('user');

        return $user;
    }

    private function admin(): User
    {
        $user = $this->activeUser();
        $user->assignRole('admin');

        return $user;
    }

    private function operationalAsset(array $overrides = []): Asset
    {
        $portfolio = Portfolio::factory()->create(['currency' => 'EUR']);

        return Asset::factory()->operational()->create(array_merge([
            'portfolio_id' => $portfolio->id,
            'name' => 'Kayes Solar',
            'expected_annual_production' => 3650,
            'expected_annual_revenue' => 730000,
        ], $overrides));
    }

    // ---- Orion resource -----------------------------------------------------

    public function test_any_authenticated_account_can_read_the_series(): void
    {
        $asset = $this->operationalAsset();
        AssetMetric::factory()->count(3)->metric('production')->forAsset($asset)->sequence(
            ['measured_on' => '2026-01-01'],
            ['measured_on' => '2026-01-02'],
            ['measured_on' => '2026-01-03'],
        )->create();

        Sanctum::actingAs($this->member());

        $response = $this->getJson('/api/asset-metrics')->assertOk();

        $this->assertCount(3, $response->json('data'));
    }

    public function test_reading_the_series_requires_authentication(): void
    {
        $this->getJson('/api/asset-metrics')->assertStatus(401);
    }

    public function test_a_member_cannot_type_a_measurement_by_hand(): void
    {
        $asset = $this->operationalAsset();
        Sanctum::actingAs($this->member());

        $this->postJson('/api/asset-metrics', [
            'asset_id' => $asset->id,
            'metric' => 'production',
            'measured_on' => '2026-01-01',
            'value' => 42,
        ])->assertStatus(403);

        $this->assertDatabaseCount('asset_metrics', 0);
    }

    public function test_an_admin_can_type_a_measurement_and_it_carries_its_provenance(): void
    {
        $asset = $this->operationalAsset();
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $this->postJson('/api/asset-metrics', [
            'asset_id' => $asset->id,
            'metric' => 'production',
            'measured_on' => '2026-01-01',
            'value' => 1234.5,
        ])->assertSuccessful();

        $metric = AssetMetric::query()->firstOrFail();

        $this->assertSame('production', $metric->metric);
        $this->assertSame('MWh', $metric->unit);
        $this->assertSame('manual', $metric->source);
        $this->assertSame($admin->id, $metric->created_by);
        $this->assertNull($metric->metric_import_id);
    }

    public function test_a_revenue_measurement_inherits_the_asset_currency(): void
    {
        $asset = $this->operationalAsset(['currency' => 'XOF']);
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/asset-metrics', [
            'asset_id' => $asset->id,
            'metric' => 'revenue',
            'measured_on' => '2026-01-01',
            'value' => 900,
        ])->assertSuccessful();

        $this->assertSame('XOF', AssetMetric::query()->firstOrFail()->unit);
    }

    public function test_an_unknown_metric_or_an_out_of_bounds_value_is_refused(): void
    {
        $asset = $this->operationalAsset();
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/asset-metrics', [
            'asset_id' => $asset->id,
            'metric' => 'moonlight',
            'measured_on' => '2026-01-01',
            'value' => 1,
        ])->assertStatus(422)->assertJsonValidationErrors('metric');

        $this->postJson('/api/asset-metrics', [
            'asset_id' => $asset->id,
            'metric' => 'availability',
            'measured_on' => '2026-01-01',
            'value' => 130,
        ])->assertStatus(422)->assertJsonValidationErrors('value');
    }

    public function test_the_same_day_cannot_be_reported_twice_for_the_same_metric(): void
    {
        $asset = $this->operationalAsset();
        AssetMetric::factory()->metric('production')->forAsset($asset)->on('2026-01-01', 10)->create();

        Sanctum::actingAs($this->admin());

        $this->postJson('/api/asset-metrics', [
            'asset_id' => $asset->id,
            'metric' => 'production',
            'measured_on' => '2026-01-01',
            'value' => 20,
        ])->assertStatus(422)->assertJsonValidationErrors('measured_on');

        $this->assertDatabaseCount('asset_metrics', 1);
    }

    public function test_the_default_order_is_the_newest_day_first(): void
    {
        $asset = $this->operationalAsset();
        AssetMetric::factory()->metric('production')->forAsset($asset)->on('2026-01-01', 10)->create();
        AssetMetric::factory()->metric('production')->forAsset($asset)->on('2026-03-01', 30)->create();
        AssetMetric::factory()->metric('production')->forAsset($asset)->on('2026-02-01', 20)->create();

        Sanctum::actingAs($this->member());

        $days = collect($this->getJson('/api/asset-metrics')->assertOk()->json('data'))
            ->pluck('measured_on')
            ->all();

        $this->assertSame(['2026-03-01', '2026-02-01', '2026-01-01'], $days);
    }

    public function test_the_search_endpoint_filters_by_metric(): void
    {
        $asset = $this->operationalAsset();
        AssetMetric::factory()->metric('production')->forAsset($asset)->on('2026-01-01', 10)->create();
        AssetMetric::factory()->metric('consumption')->forAsset($asset)->on('2026-01-01', 5)->create();

        Sanctum::actingAs($this->member());

        $response = $this->postJson('/api/asset-metrics/search', [
            'filters' => [['field' => 'metric', 'operator' => '=', 'value' => 'production']],
            'sort' => [['field' => 'measured_on', 'direction' => 'asc']],
        ])->assertOk();

        $this->assertCount(1, $response->json('data'));
        $this->assertSame('production', $response->json('data.0.metric'));
    }

    // ---- Series endpoint ----------------------------------------------------

    public function test_the_series_aggregates_by_month_with_a_sum_and_prorates_the_expected_target(): void
    {
        $asset = $this->operationalAsset();

        foreach ([['2026-01-05', 100], ['2026-01-20', 150], ['2026-02-10', 200]] as [$day, $value]) {
            AssetMetric::factory()->metric('production')->forAsset($asset)->on($day, $value)->create();
        }

        Sanctum::actingAs($this->member());

        $body = $this->getJson("/api/assets/{$asset->id}/metrics/series?metric=production&granularity=month&from=2026-01-01&to=2026-02-28")
            ->assertOk()
            ->json('data');

        $this->assertSame('production', $body['metric']);
        $this->assertSame('month', $body['granularity']);
        $this->assertSame('MWh', $body['asset']['unit']);
        $this->assertSame($asset->id, $body['asset']['id']);

        $this->assertCount(2, $body['points']);
        $this->assertSame('2026-01', $body['points'][0]['period']);
        $this->assertEqualsWithDelta(250.0, $body['points'][0]['value'], 0.0001);
        $this->assertSame('2026-02', $body['points'][1]['period']);
        $this->assertEqualsWithDelta(200.0, $body['points'][1]['value'], 0.0001);

        // 3650 MWh/year over a 365-day year is 10 MWh/day: 310 in January, 280
        // over the 28 days of February inside the range.
        $this->assertEqualsWithDelta(310.0, $body['points'][0]['expected'], 0.0001);
        $this->assertEqualsWithDelta(280.0, $body['points'][1]['expected'], 0.0001);

        $this->assertEqualsWithDelta(450.0, $body['totals']['value'], 0.0001);
        $this->assertEqualsWithDelta(590.0, $body['totals']['expected'], 0.0001);
        $this->assertEqualsWithDelta(76.3, $body['totals']['achievement_rate'], 0.0001);
    }

    public function test_the_series_averages_a_rate_by_day_and_by_month(): void
    {
        $asset = $this->operationalAsset();
        AssetMetric::factory()->metric('availability')->forAsset($asset)->on('2026-03-01', 80)->create();
        AssetMetric::factory()->metric('availability')->forAsset($asset)->on('2026-03-02', 100)->create();

        Sanctum::actingAs($this->member());

        $daily = $this->getJson("/api/assets/{$asset->id}/metrics/series?metric=availability&granularity=day&from=2026-03-01&to=2026-03-03")
            ->assertOk()
            ->json('data');

        $this->assertSame('avg', $daily['aggregation']);
        $this->assertEquals(
            [['2026-03-01', 80.0], ['2026-03-02', 100.0], ['2026-03-03', null]],
            array_map(fn (array $point): array => [$point['period'], $point['value']], $daily['points'])
        );

        // A rate has no annual target on the asset, so no expected line.
        $this->assertNull($daily['points'][0]['expected']);
        $this->assertNull($daily['totals']['expected']);
        $this->assertNull($daily['totals']['achievement_rate']);
        $this->assertEqualsWithDelta(90.0, $daily['totals']['value'], 0.0001);

        $monthly = $this->getJson("/api/assets/{$asset->id}/metrics/series?metric=availability&granularity=month&from=2026-03-01&to=2026-03-31")
            ->assertOk()
            ->json('data');

        $this->assertCount(1, $monthly['points']);
        $this->assertEqualsWithDelta(90.0, $monthly['points'][0]['value'], 0.0001);
    }

    public function test_the_series_refuses_an_unknown_metric_or_granularity(): void
    {
        $asset = $this->operationalAsset();
        Sanctum::actingAs($this->member());

        $this->getJson("/api/assets/{$asset->id}/metrics/series?metric=moonlight")
            ->assertStatus(422)
            ->assertJsonValidationErrors('metric');

        $this->getJson("/api/assets/{$asset->id}/metrics/series?metric=production&granularity=fortnight")
            ->assertStatus(422)
            ->assertJsonValidationErrors('granularity');

        $this->getJson("/api/assets/{$asset->id}/metrics/series")
            ->assertStatus(422)
            ->assertJsonValidationErrors('metric');
    }

    public function test_the_series_requires_authentication_and_a_known_asset(): void
    {
        $asset = $this->operationalAsset();

        $this->getJson("/api/assets/{$asset->id}/metrics/series?metric=production")->assertStatus(401);

        Sanctum::actingAs($this->member());
        $this->getJson('/api/assets/999999/metrics/series?metric=production')->assertStatus(404);
    }

    public function test_the_series_defaults_to_the_range_of_the_stored_data(): void
    {
        $asset = $this->operationalAsset();
        AssetMetric::factory()->metric('production')->forAsset($asset)->on('2026-01-15', 100)->create();
        AssetMetric::factory()->metric('production')->forAsset($asset)->on('2026-03-15', 300)->create();

        Sanctum::actingAs($this->member());

        $body = $this->getJson("/api/assets/{$asset->id}/metrics/series?metric=production")
            ->assertOk()
            ->json('data');

        $this->assertSame('2026-01-15', $body['from']);
        $this->assertSame('2026-03-15', $body['to']);
        $this->assertSame(['2026-01', '2026-02', '2026-03'], array_column($body['points'], 'period'));
        $this->assertEqualsWithDelta(0.0, $body['points'][1]['value'], 0.0001);
    }
}
