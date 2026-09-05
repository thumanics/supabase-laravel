<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetAlert;
use App\Models\AssetMetric;
use App\Models\Portfolio;
use App\Models\User;
use App\Notifications\AssetAlertRaised;
use App\Services\Alerts\AssetAlertEvaluator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Contract of the alerting half of lot 3.
 *
 * The point of the lot is IDEMPOTENCE: a nightly pass over a still-failing
 * asset must refresh one row, never accumulate a stream of duplicates nobody
 * reads. Most of what follows evaluates the same asset twice on purpose.
 *
 * The response shapes asserted here are consumed verbatim by the Angular app,
 * so the assertions double as the API specification.
 */
class AssetAlertTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The reference date every evaluation in this file is run against. 2026 is
     * not a leap year, so a declared 3650/year is exactly 10 a day and the
     * 30-day window expects exactly 300 — the figures below are readable
     * rather than approximated.
     */
    private const REFERENCE = '2026-06-30';

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);

        Carbon::setTestNow(CarbonImmutable::parse(self::REFERENCE.' 08:00:00'));
        Notification::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // ---- Fixtures -----------------------------------------------------------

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

    /**
     * An asset expected to produce 10 a day and declaring no revenue target,
     * so the only metric that can raise an underperformance alert is
     * production.
     */
    private function producingAsset(array $overrides = []): Asset
    {
        $portfolio = Portfolio::factory()->create(['currency' => 'EUR']);

        return Asset::factory()->operational()->create(array_merge([
            'portfolio_id' => $portfolio->id,
            'name' => 'Kayes Solar',
            'expected_annual_production' => 3650,
            'expected_annual_revenue' => null,
        ], $overrides));
    }

    /**
     * `$days` consecutive daily production points, the most recent one the day
     * BEFORE the reference date.
     *
     * The last day of the window is deliberately left empty. `measured_on` is a
     * DATE column, and the two drivers this application runs on do not compare
     * it to a string the same way: MySQL casts and includes the boundary day,
     * SQLite stores `2026-06-30 00:00:00` and sorts it after `'2026-06-30'`,
     * excluding it. Leaving the boundary empty makes every figure below
     * identical on both, so these assertions pin the domain rule rather than
     * the driver.
     */
    private function seedProduction(Asset $asset, float $dailyValue, int $days = 29, ?string $endingOn = null): void
    {
        $end = CarbonImmutable::parse($endingOn ?? '2026-06-29');

        for ($offset = 0; $offset < $days; $offset++) {
            AssetMetric::factory()->forAsset($asset)->metric('production')->create([
                'measured_on' => $end->subDays($offset)->format('Y-m-d'),
                'value' => $dailyValue,
            ]);
        }
    }

    private function evaluator(): AssetAlertEvaluator
    {
        return app(AssetAlertEvaluator::class);
    }

    /**
     * @return array<string, int>
     */
    private function evaluate(Asset $asset, bool $dryRun = false): array
    {
        return $this->evaluator()->evaluate($asset, self::REFERENCE, $dryRun);
    }

    // ---- The evaluator ------------------------------------------------------

    public function test_an_asset_below_the_critical_threshold_raises_one_critical_alert(): void
    {
        $asset = $this->producingAsset();
        // 5 a day against an expected 10: 145 realised over the 29 reported
        // days, for the 300 the 30-day window expects.
        $this->seedProduction($asset, 5.0);

        $summary = $this->evaluate($asset);

        $this->assertSame(1, $summary['evaluated']);
        $this->assertSame(1, $summary['raised']);

        $this->assertSame(1, AssetAlert::count());

        $alert = AssetAlert::first();
        $this->assertSame(AssetAlert::TYPE_UNDERPERFORMANCE, $alert->type);
        $this->assertSame('production', $alert->metric);
        $this->assertSame(AssetAlert::SEVERITY_CRITICAL, $alert->severity);
        $this->assertSame(AssetAlert::STATUS_OPEN, $alert->status);
        $this->assertSame(48.3, (float) $alert->achievement_rate);
        $this->assertSame(145.0, (float) $alert->realised);
        $this->assertSame(300.0, (float) $alert->expected);
        $this->assertSame(29, $alert->days_covered);
        $this->assertSame('2026-06-01', $alert->window_start->format('Y-m-d'));
        $this->assertSame('2026-06-30', $alert->window_end->format('Y-m-d'));
        $this->assertSame($asset->portfolio_id, $alert->portfolio_id);
        $this->assertNotNull($alert->raised_at);
        $this->assertNotNull($alert->last_evaluated_at);
    }

    public function test_a_second_evaluation_updates_the_live_alert_instead_of_duplicating_it(): void
    {
        $asset = $this->producingAsset();
        $this->seedProduction($asset, 5.0);

        $this->evaluate($asset);
        $first = AssetAlert::first();

        Carbon::setTestNow(CarbonImmutable::parse('2026-06-30 20:00:00'));
        $summary = $this->evaluate($asset);

        $this->assertSame(0, $summary['raised']);
        $this->assertSame(1, $summary['updated']);
        $this->assertSame(1, AssetAlert::count(), 'A re-evaluation must never raise a second live alert.');

        $second = AssetAlert::first();
        $this->assertSame($first->id, $second->id);
        $this->assertSame($first->raised_at->toDateTimeString(), $second->raised_at->toDateTimeString());
        $this->assertTrue($second->last_evaluated_at->greaterThan($first->last_evaluated_at));
    }

    public function test_a_recovering_asset_resolves_its_live_alert(): void
    {
        $asset = $this->producingAsset();
        $this->seedProduction($asset, 5.0);

        $this->evaluate($asset);
        $this->assertSame(AssetAlert::STATUS_OPEN, AssetAlert::first()->status);

        // The operator caught up: 10 a day is the target, and 96.7% of the
        // window is above the 95% warning threshold.
        AssetMetric::query()->where('asset_id', $asset->id)->update(['value' => 10]);

        $summary = $this->evaluate($asset);

        $this->assertSame(1, $summary['resolved']);
        $this->assertSame(1, AssetAlert::count());

        $alert = AssetAlert::first();
        $this->assertSame(AssetAlert::STATUS_RESOLVED, $alert->status);
        $this->assertNotNull($alert->resolved_at);
        $this->assertSame(96.7, (float) $alert->achievement_rate);
    }

    public function test_an_escalation_reopens_an_acknowledged_alert(): void
    {
        $asset = $this->producingAsset();
        // 9 a day: 87% of target, a warning but not yet critical.
        $this->seedProduction($asset, 9.0);

        $this->evaluate($asset);

        $alert = AssetAlert::first();
        $this->assertSame(AssetAlert::SEVERITY_WARNING, $alert->severity);

        $alert->forceFill([
            'status' => AssetAlert::STATUS_ACKNOWLEDGED,
            'acknowledged_at' => now(),
            'acknowledged_by' => $this->admin()->id,
        ])->save();

        // A routine re-evaluation leaves the acknowledgement alone.
        $this->evaluate($asset);
        $this->assertSame(AssetAlert::STATUS_ACKNOWLEDGED, AssetAlert::first()->status);

        // It got worse: 48% of target.
        AssetMetric::query()->where('asset_id', $asset->id)->update(['value' => 5]);
        $summary = $this->evaluate($asset);

        $this->assertSame(1, $summary['escalated']);
        $this->assertSame(1, AssetAlert::count());

        $reopened = AssetAlert::first();
        $this->assertSame(AssetAlert::SEVERITY_CRITICAL, $reopened->severity);
        $this->assertSame(AssetAlert::STATUS_OPEN, $reopened->status);
        $this->assertNull($reopened->acknowledged_at);
        $this->assertNull($reopened->acknowledged_by);
    }

    public function test_an_asset_with_too_few_reported_days_is_not_judged(): void
    {
        $asset = $this->producingAsset();
        // Three days at a tenth of the target: catastrophic, but far too thin
        // to accuse an operator on.
        $this->seedProduction($asset, 1.0, days: 3);

        $summary = $this->evaluate($asset);

        $this->assertSame(1, $summary['evaluated']);
        $this->assertSame(0, $summary['raised']);
        $this->assertSame(0, AssetAlert::count());
    }

    public function test_a_silent_asset_raises_a_missing_data_alert(): void
    {
        $asset = $this->producingAsset();
        // One point, ten days before the reference date: past the 7-day
        // threshold, short of the 14 days that would make it critical.
        $this->seedProduction($asset, 10.0, days: 1, endingOn: '2026-06-20');

        $summary = $this->evaluate($asset);

        $this->assertSame(1, $summary['raised']);
        $this->assertSame(1, AssetAlert::count());

        $alert = AssetAlert::first();
        $this->assertSame(AssetAlert::TYPE_MISSING_DATA, $alert->type);
        $this->assertNull($alert->metric);
        $this->assertSame(AssetAlert::SEVERITY_WARNING, $alert->severity);
        $this->assertSame('2026-06-20', $alert->last_measured_on->format('Y-m-d'));
        $this->assertSame(10, $alert->details['days_silent']);
    }

    public function test_a_long_silence_is_critical_and_recovers_when_the_operator_reports_again(): void
    {
        $asset = $this->producingAsset();
        $this->seedProduction($asset, 10.0, days: 1, endingOn: '2026-06-01');

        $this->evaluate($asset);
        $this->assertSame(AssetAlert::SEVERITY_CRITICAL, AssetAlert::first()->severity);

        AssetMetric::factory()->forAsset($asset)->metric('production')->create([
            'measured_on' => self::REFERENCE,
            'value' => 10,
        ]);

        $summary = $this->evaluate($asset);

        $this->assertSame(1, $summary['resolved']);
        $this->assertSame(AssetAlert::STATUS_RESOLVED, AssetAlert::first()->status);
    }

    public function test_a_non_measuring_asset_is_never_evaluated(): void
    {
        $asset = $this->producingAsset(['status' => 'planned']);

        $summary = $this->evaluate($asset);

        $this->assertSame(0, $summary['evaluated']);
        $this->assertSame(1, $summary['skipped']);
        $this->assertSame(0, AssetAlert::count());
    }

    public function test_raising_an_alert_notifies_the_administrators_only(): void
    {
        $admin = $this->admin();
        $member = $this->member();

        $asset = $this->producingAsset();
        $this->seedProduction($asset, 5.0);

        $this->evaluate($asset);

        Notification::assertSentTo($admin, AssetAlertRaised::class);
        Notification::assertNotSentTo($member, AssetAlertRaised::class);

        // A routine re-evaluation must not re-announce the same problem.
        Notification::fake();
        $this->evaluate($asset);
        Notification::assertNothingSent();
    }

    public function test_a_dry_run_reports_without_writing(): void
    {
        $asset = $this->producingAsset();
        $this->seedProduction($asset, 5.0);

        $summary = $this->evaluate($asset, dryRun: true);

        $this->assertSame(1, $summary['raised']);
        $this->assertSame(0, AssetAlert::count());
    }

    // ---- The command --------------------------------------------------------

    public function test_the_command_evaluates_a_single_portfolio_on_a_given_date(): void
    {
        $judged = $this->producingAsset();
        $this->seedProduction($judged, 5.0);

        $spared = $this->producingAsset(['name' => 'Other Site']);
        $this->seedProduction($spared, 5.0);

        $this->artisan('assets:evaluate-alerts', [
            '--portfolio' => $judged->portfolio->slug,
            '--date' => self::REFERENCE,
        ])->assertExitCode(0);

        $this->assertSame(1, AssetAlert::count());
        $this->assertSame($judged->id, AssetAlert::first()->asset_id);
    }

    public function test_the_command_dry_run_writes_nothing(): void
    {
        $asset = $this->producingAsset();
        $this->seedProduction($asset, 5.0);

        $this->artisan('assets:evaluate-alerts', ['--date' => self::REFERENCE, '--dry-run' => true])
            ->assertExitCode(0);

        $this->assertSame(0, AssetAlert::count());
    }

    public function test_the_command_refuses_an_unknown_portfolio(): void
    {
        $this->artisan('assets:evaluate-alerts', ['--portfolio' => 'nope'])->assertExitCode(1);
    }

    // ---- The read API -------------------------------------------------------

    public function test_any_authenticated_account_can_list_alerts(): void
    {
        $asset = $this->producingAsset();
        AssetAlert::factory()->forAsset($asset)->create();

        Sanctum::actingAs($this->member());

        $response = $this->getJson('/api/asset-alerts')->assertOk();

        $response->assertJsonStructure([
            'data' => [
                '*' => [
                    'id', 'asset_id', 'portfolio_id', 'type', 'metric', 'severity', 'status',
                    'achievement_rate', 'realised', 'expected', 'window_start', 'window_end',
                    'days_covered', 'last_measured_on', 'details', 'raised_at',
                    'asset_name', 'asset_slug', 'portfolio_name', 'portfolio_slug',
                ],
            ],
        ]);

        $this->assertSame($asset->name, $response->json('data.0.asset_name'));
    }

    public function test_alerts_are_filterable_and_reachable_one_by_one(): void
    {
        $asset = $this->producingAsset();
        $critical = AssetAlert::factory()->forAsset($asset)->critical()->create();
        AssetAlert::factory()->forAsset($asset)->warning()->create(['metric' => 'revenue']);

        Sanctum::actingAs($this->member());

        $this->postJson('/api/asset-alerts/search?limit=20', [
            'filters' => [
                ['field' => 'severity', 'operator' => '=', 'value' => 'critical'],
            ],
        ])
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $critical->id);

        $this->getJson("/api/asset-alerts/{$critical->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $critical->id)
            ->assertJsonPath('data.severity', 'critical');
    }

    public function test_alerts_cannot_be_created_updated_or_deleted_through_orion(): void
    {
        $asset = $this->producingAsset();
        $alert = AssetAlert::factory()->forAsset($asset)->create();

        // Even an administrator: the evaluator is the only writer of the table.
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/asset-alerts', [
            'asset_id' => $asset->id,
            'portfolio_id' => $asset->portfolio_id,
            'type' => 'underperformance',
            'severity' => 'critical',
            'window_start' => '2026-06-01',
            'window_end' => '2026-06-30',
        ])->assertStatus(403);

        $this->patchJson("/api/asset-alerts/{$alert->id}", ['severity' => 'warning'])->assertStatus(403);
        $this->deleteJson("/api/asset-alerts/{$alert->id}")->assertStatus(403);

        $this->assertSame(1, AssetAlert::count());
        $this->assertSame('critical', $alert->fresh()->severity);
    }

    // ---- Acknowledge / resolve ---------------------------------------------

    public function test_an_administrator_can_acknowledge_an_alert(): void
    {
        $asset = $this->producingAsset();
        $alert = AssetAlert::factory()->forAsset($asset)->create();
        $admin = $this->admin();

        Sanctum::actingAs($admin);

        $this->postJson("/api/asset-alerts/{$alert->id}/acknowledge")
            ->assertOk()
            ->assertJsonPath('data.status', 'acknowledged')
            ->assertJsonPath('data.acknowledged_by', $admin->id);

        $alert->refresh();
        $this->assertSame(AssetAlert::STATUS_ACKNOWLEDGED, $alert->status);
        $this->assertNotNull($alert->acknowledged_at);
    }

    public function test_an_administrator_can_resolve_an_alert(): void
    {
        $asset = $this->producingAsset();
        $alert = AssetAlert::factory()->forAsset($asset)->create();

        Sanctum::actingAs($this->admin());

        $this->postJson("/api/asset-alerts/{$alert->id}/resolve")
            ->assertOk()
            ->assertJsonPath('data.status', 'resolved');

        $this->assertNotNull($alert->fresh()->resolved_at);
    }

    public function test_a_member_cannot_acknowledge_or_resolve_an_alert(): void
    {
        $asset = $this->producingAsset();
        $alert = AssetAlert::factory()->forAsset($asset)->create();

        Sanctum::actingAs($this->member());

        $this->postJson("/api/asset-alerts/{$alert->id}/acknowledge")->assertStatus(403);
        $this->postJson("/api/asset-alerts/{$alert->id}/resolve")->assertStatus(403);

        $this->assertSame(AssetAlert::STATUS_OPEN, $alert->fresh()->status);
    }

    public function test_acknowledging_and_resolving_require_authentication(): void
    {
        $asset = $this->producingAsset();
        $alert = AssetAlert::factory()->forAsset($asset)->create();

        $this->postJson("/api/asset-alerts/{$alert->id}/acknowledge")->assertStatus(401);
        $this->postJson("/api/asset-alerts/{$alert->id}/resolve")->assertStatus(401);
    }

    public function test_a_resolved_alert_cannot_be_acknowledged(): void
    {
        $asset = $this->producingAsset();
        $alert = AssetAlert::factory()->forAsset($asset)->resolved()->create();

        Sanctum::actingAs($this->admin());

        $this->postJson("/api/asset-alerts/{$alert->id}/acknowledge")
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->postJson("/api/asset-alerts/{$alert->id}/resolve")
            ->assertStatus(422)
            ->assertJsonValidationErrors('status');

        $this->assertSame(AssetAlert::STATUS_RESOLVED, $alert->fresh()->status);
    }

    public function test_acknowledging_an_unknown_alert_is_a_404(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/asset-alerts/999999/acknowledge')->assertStatus(404);
    }
}
