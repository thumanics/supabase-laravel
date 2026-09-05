<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetAlert;
use App\Models\AssetMetric;
use App\Models\Portfolio;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Contract of GET /api/portfolios/{slug}/performance, the consolidated view the
 * dashboard draws.
 *
 * The figures are deliberately round: January 2026 holds 31 days of a 365-day
 * year, so an asset declaring 3650 a year expects exactly 310 over the month.
 * The response shape is consumed verbatim by the Angular app, so the assertions
 * double as the API specification.
 */
class PortfolioPerformanceTest extends TestCase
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

    /**
     * A portfolio of two producing assets charted over January 2026, which
     * expects 31 days of target:
     *
     *  - Alpha expects 10 a day and delivers 5 on 30 days  → 150 for 310, 48.4%
     *  - Beta  expects 20 a day and delivers 20 on 30 days → 600 for 620, 96.8%
     *
     * Consolidated: 750 realised for 930 expected, 80.6%.
     *
     * @return array{0: Portfolio, 1: Asset, 2: Asset}
     */
    private function portfolioOfTwo(): array
    {
        $portfolio = Portfolio::factory()->create(['currency' => 'EUR', 'name' => 'Sahel Energy']);

        $alpha = Asset::factory()->operational()->create([
            'portfolio_id' => $portfolio->id,
            'name' => 'Alpha Plant',
            'expected_annual_production' => 3650,
            'expected_annual_revenue' => null,
        ]);

        $beta = Asset::factory()->operational()->create([
            'portfolio_id' => $portfolio->id,
            'name' => 'Beta Plant',
            'expected_annual_production' => 7300,
            'expected_annual_revenue' => null,
        ]);

        $this->seedJanuary($alpha, 5.0);
        $this->seedJanuary($beta, 20.0);

        return [$portfolio, $alpha, $beta];
    }

    /**
     * The 31st is deliberately left empty. `measured_on` is a DATE column and
     * the two drivers this application runs on do not compare it to a string
     * the same way: MySQL casts and includes the boundary day, SQLite stores
     * `2026-01-31 00:00:00` and sorts it after `'2026-01-31'`, excluding it.
     * Leaving the last day of the range empty makes every figure below
     * identical on both.
     */
    private function seedJanuary(Asset $asset, float $dailyValue): void
    {
        $day = CarbonImmutable::parse('2026-01-01');

        for ($offset = 0; $offset < 30; $offset++) {
            AssetMetric::factory()->forAsset($asset)->metric('production')->create([
                'measured_on' => $day->addDays($offset)->format('Y-m-d'),
                'value' => $dailyValue,
            ]);
        }
    }

    private function performance(Portfolio $portfolio, array $query = [])
    {
        $query = array_merge(['metric' => 'production', 'from' => '2026-01-01', 'to' => '2026-01-31'], $query);

        return $this->getJson('/api/portfolios/'.$portfolio->slug.'/performance?'.http_build_query($query));
    }

    // ---- Access -------------------------------------------------------------

    public function test_the_endpoint_requires_authentication(): void
    {
        $portfolio = Portfolio::factory()->create();

        $this->getJson('/api/portfolios/'.$portfolio->slug.'/performance?metric=production')
            ->assertStatus(401);
    }

    public function test_reads_are_open_to_any_authenticated_account(): void
    {
        [$portfolio] = $this->portfolioOfTwo();

        Sanctum::actingAs($this->member());

        $this->performance($portfolio)->assertOk();
    }

    public function test_an_unknown_portfolio_is_a_404(): void
    {
        Sanctum::actingAs($this->member());

        $this->getJson('/api/portfolios/nope/performance?metric=production')->assertStatus(404);
    }

    // ---- The payload --------------------------------------------------------

    public function test_it_returns_the_consolidated_totals_points_and_per_asset_rows(): void
    {
        [$portfolio, $alpha, $beta] = $this->portfolioOfTwo();

        Sanctum::actingAs($this->member());

        $response = $this->performance($portfolio, ['granularity' => 'month'])->assertOk();

        $response->assertJsonStructure([
            'data' => [
                'portfolio' => ['id', 'name', 'slug', 'currency'],
                'metric', 'granularity', 'from', 'to', 'unit', 'aggregation',
                'totals' => ['value', 'expected', 'achievement_rate'],
                'points' => ['*' => ['period', 'value', 'expected']],
                'assets' => ['*' => [
                    'id', 'name', 'slug', 'status', 'value', 'expected',
                    'achievement_rate', 'severity', 'last_measured_on',
                ]],
                'alerts' => ['open', 'critical', 'warning'],
            ],
        ]);

        $response
            ->assertJsonPath('data.portfolio.slug', $portfolio->slug)
            ->assertJsonPath('data.portfolio.currency', 'EUR')
            ->assertJsonPath('data.metric', 'production')
            ->assertJsonPath('data.granularity', 'month')
            ->assertJsonPath('data.from', '2026-01-01')
            ->assertJsonPath('data.to', '2026-01-31')
            ->assertJsonPath('data.unit', 'MWh')
            ->assertJsonPath('data.aggregation', 'sum')
            ->assertJsonPath('data.totals.value', 750)
            ->assertJsonPath('data.totals.expected', 930)
            ->assertJsonPath('data.totals.achievement_rate', 80.6);

        // The portfolio points are the sum of its assets' series per period.
        $response
            ->assertJsonCount(1, 'data.points')
            ->assertJsonPath('data.points.0.period', '2026-01')
            ->assertJsonPath('data.points.0.value', 750)
            ->assertJsonPath('data.points.0.expected', 930);

        // Assets come ordered by name.
        $response
            ->assertJsonCount(2, 'data.assets')
            ->assertJsonPath('data.assets.0.id', $alpha->id)
            ->assertJsonPath('data.assets.0.value', 150)
            ->assertJsonPath('data.assets.0.expected', 310)
            ->assertJsonPath('data.assets.0.achievement_rate', 48.4)
            ->assertJsonPath('data.assets.0.status', 'operational')
            ->assertJsonPath('data.assets.0.last_measured_on', '2026-01-30')
            ->assertJsonPath('data.assets.0.severity', null)
            ->assertJsonPath('data.assets.1.id', $beta->id)
            ->assertJsonPath('data.assets.1.value', 600)
            ->assertJsonPath('data.assets.1.achievement_rate', 96.8);
    }

    public function test_a_daily_granularity_returns_one_point_per_day(): void
    {
        [$portfolio] = $this->portfolioOfTwo();

        Sanctum::actingAs($this->member());

        $this->performance($portfolio, ['granularity' => 'day'])
            ->assertOk()
            ->assertJsonCount(31, 'data.points')
            ->assertJsonPath('data.points.0.period', '2026-01-01')
            ->assertJsonPath('data.points.0.value', 25)
            ->assertJsonPath('data.points.0.expected', 30)
            // The last day of the range carries no measurement: a summed
            // metric reads 0 there, and the target is still expected.
            ->assertJsonPath('data.points.30.period', '2026-01-31')
            ->assertJsonPath('data.points.30.value', 0)
            ->assertJsonPath('data.points.30.expected', 30);
    }

    public function test_it_carries_the_live_alert_counters_and_the_worst_severity_per_asset(): void
    {
        [$portfolio, $alpha, $beta] = $this->portfolioOfTwo();

        AssetAlert::factory()->forAsset($alpha)->critical()->create();
        AssetAlert::factory()->forAsset($alpha)->warning()->create(['metric' => 'revenue']);
        AssetAlert::factory()->forAsset($beta)->warning()->create();
        // Closed findings never colour a dashboard.
        AssetAlert::factory()->forAsset($beta)->critical()->resolved()->create(['metric' => 'revenue']);

        Sanctum::actingAs($this->member());

        $this->performance($portfolio)
            ->assertOk()
            ->assertJsonPath('data.alerts.open', 3)
            ->assertJsonPath('data.alerts.critical', 1)
            ->assertJsonPath('data.alerts.warning', 2)
            // The worst LIVE severity standing against the asset.
            ->assertJsonPath('data.assets.0.severity', 'critical')
            ->assertJsonPath('data.assets.1.severity', 'warning');
    }

    public function test_an_asset_without_a_target_reports_a_null_expected_rather_than_a_zero(): void
    {
        $portfolio = Portfolio::factory()->create(['currency' => 'XOF']);
        $asset = Asset::factory()->operational()->create([
            'portfolio_id' => $portfolio->id,
            'name' => 'Untargeted',
            'expected_annual_production' => null,
            'expected_annual_revenue' => null,
        ]);
        $this->seedJanuary($asset, 4.0);

        Sanctum::actingAs($this->member());

        $this->performance($portfolio)
            ->assertOk()
            ->assertJsonPath('data.totals.value', 120)
            ->assertJsonPath('data.totals.expected', null)
            ->assertJsonPath('data.totals.achievement_rate', null);
    }

    public function test_a_rate_metric_is_averaged_across_the_portfolio_not_summed(): void
    {
        $portfolio = Portfolio::factory()->create(['currency' => 'EUR']);

        foreach ([80.0, 100.0] as $index => $value) {
            $asset = Asset::factory()->operational()->create([
                'portfolio_id' => $portfolio->id,
                'name' => 'Site '.$index,
                'expected_annual_production' => null,
                'expected_annual_revenue' => null,
            ]);

            AssetMetric::factory()->forAsset($asset)->metric('availability')->create([
                'measured_on' => '2026-01-10',
                'value' => $value,
            ]);
        }

        Sanctum::actingAs($this->member());

        $this->performance($portfolio, ['metric' => 'availability'])
            ->assertOk()
            ->assertJsonPath('data.aggregation', 'avg')
            ->assertJsonPath('data.unit', '%')
            ->assertJsonPath('data.totals.value', 90);
    }

    public function test_the_currency_placeholder_resolves_to_the_portfolio_currency(): void
    {
        [$portfolio] = $this->portfolioOfTwo();

        Sanctum::actingAs($this->member());

        $this->performance($portfolio, ['metric' => 'revenue'])
            ->assertOk()
            ->assertJsonPath('data.unit', 'EUR');
    }

    public function test_an_empty_portfolio_answers_with_empty_series(): void
    {
        $portfolio = Portfolio::factory()->create(['currency' => 'XOF']);

        Sanctum::actingAs($this->member());

        $this->performance($portfolio)
            ->assertOk()
            ->assertJsonCount(0, 'data.points')
            ->assertJsonCount(0, 'data.assets')
            ->assertJsonPath('data.alerts.open', 0);
    }

    // ---- Input is checked before anything is queried ------------------------

    public function test_an_unknown_metric_is_refused(): void
    {
        [$portfolio] = $this->portfolioOfTwo();

        Sanctum::actingAs($this->member());

        $this->performance($portfolio, ['metric' => 'profit'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('metric');
    }

    public function test_a_missing_metric_is_refused(): void
    {
        [$portfolio] = $this->portfolioOfTwo();

        Sanctum::actingAs($this->member());

        $this->getJson('/api/portfolios/'.$portfolio->slug.'/performance')
            ->assertStatus(422)
            ->assertJsonValidationErrors('metric');
    }

    public function test_an_unknown_granularity_is_refused(): void
    {
        [$portfolio] = $this->portfolioOfTwo();

        Sanctum::actingAs($this->member());

        $this->performance($portfolio, ['granularity' => 'week'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('granularity');
    }

    public function test_a_range_too_wide_for_the_granularity_is_refused(): void
    {
        [$portfolio] = $this->portfolioOfTwo();

        Sanctum::actingAs($this->member());

        $this->performance($portfolio, [
            'granularity' => 'day',
            'from' => '2000-01-01',
            'to' => '2026-01-01',
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('granularity');
    }

    public function test_an_inverted_range_is_refused(): void
    {
        [$portfolio] = $this->portfolioOfTwo();

        Sanctum::actingAs($this->member());

        $this->performance($portfolio, ['from' => '2026-03-01', 'to' => '2026-01-01'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('to');
    }
}
