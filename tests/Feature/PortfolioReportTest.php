<?php

namespace Tests\Feature;

use App\Jobs\GeneratePortfolioReportJob;
use App\Models\Asset;
use App\Models\AssetMetric;
use App\Models\Portfolio;
use App\Models\PortfolioReport;
use App\Models\User;
use App\Services\Reports\PortfolioReportBuilder;
use App\Services\Reports\ReportPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Contract of the investor reporting pipeline:
 * POST /api/portfolios/{portfolio:slug}/reports.
 *
 * The clock is frozen on 2026-09-05 so the derived periods are deterministic:
 * the last complete quarter is then Q2 2026 (2026-04-01 → 2026-06-30).
 *
 * The queue connection is `sync` under phpunit, so a POST that does not fake
 * the queue runs the real render inside the request — which is deliberate: the
 * two properties the whole deliverable rests on (a real PDF lands on the disk,
 * and the stored summary never moves again) are only worth asserting end to end.
 */
class PortfolioReportTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);

        $this->travelTo(CarbonImmutable::parse('2026-09-05 09:00:00'));

        $this->disk = PortfolioReport::disk();
        Storage::fake($this->disk);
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

    private function portfolio(): Portfolio
    {
        return Portfolio::factory()->currency('EUR')->create(['name' => 'Portefeuille Sahel']);
    }

    /**
     * A portfolio with one operational asset reporting through the whole of
     * Q2 2026, so every block of the report has something to say.
     */
    private function portfolioWithData(): Portfolio
    {
        $portfolio = $this->portfolio();

        $asset = Asset::factory()->operational()->forPortfolio($portfolio)->create([
            'name' => 'Centrale de Kaolack',
            'reference' => 'KAO-0001',
            'type' => 'solar',
            'capacity_value' => 25.5,
            'capacity_unit' => null,
            'expected_annual_production' => 36500,
            'expected_annual_revenue' => 730000,
        ]);

        // Ten declarations of 100 MWh spread over Q2 2026. They stop short of
        // 2026-06-30 on purpose: `asset_metrics.measured_on` is written as
        // `Y-m-d H:i:s` by the date cast, which a DATE column truncates under
        // MySQL but SQLite keeps verbatim — so a `BETWEEN start AND end` drops
        // the closing day of the range under the test driver only. That belongs
        // to lot 2 (MetricSeriesBuilder), and pinning a fixture to it here
        // would only make this suite driver-dependent.
        $days = [
            '2026-04-01', '2026-04-11', '2026-04-21',
            '2026-05-01', '2026-05-11', '2026-05-21', '2026-05-31',
            '2026-06-10', '2026-06-20', '2026-06-29',
        ];

        foreach ($days as $day) {
            AssetMetric::create([
                'asset_id' => $asset->id,
                'metric' => 'production',
                'measured_on' => $day,
                'value' => 100,
                'source' => 'manual',
            ]);
        }

        return $portfolio;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function generate(Portfolio $portfolio, array $payload = ['period' => 'quarter']): TestResponse
    {
        return $this->postJson("/api/portfolios/{$portfolio->slug}/reports", $payload);
    }

    // ---- Authorization and preconditions ------------------------------------

    public function test_generating_a_report_requires_authentication(): void
    {
        $this->generate($this->portfolioWithData())->assertStatus(401);
    }

    public function test_generating_a_report_requires_an_administrator(): void
    {
        $portfolio = $this->portfolioWithData();
        Sanctum::actingAs($this->member());

        $this->generate($portfolio)->assertStatus(403);

        $this->assertDatabaseCount('portfolio_reports', 0);
    }

    public function test_a_period_in_the_future_is_refused(): void
    {
        $portfolio = $this->portfolioWithData();
        Sanctum::actingAs($this->admin());

        $this->generate($portfolio, [
            'period' => 'custom',
            'period_start' => '2026-09-01',
            'period_end' => '2026-12-31',
        ])->assertStatus(422)->assertJsonValidationErrors('period');

        $this->generate($portfolio, [
            'period' => 'quarter',
            'reference_date' => '2027-01-01',
        ])->assertStatus(422)->assertJsonValidationErrors('reference_date');

        $this->assertDatabaseCount('portfolio_reports', 0);
    }

    public function test_a_portfolio_without_any_asset_is_refused(): void
    {
        $portfolio = $this->portfolio();
        Sanctum::actingAs($this->admin());

        $this->generate($portfolio)
            ->assertStatus(422)
            ->assertJsonValidationErrors('portfolio');

        $this->assertDatabaseCount('portfolio_reports', 0);
    }

    public function test_an_unknown_period_is_refused(): void
    {
        $portfolio = $this->portfolioWithData();
        Sanctum::actingAs($this->admin());

        $this->generate($portfolio, ['period' => 'fortnight'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('period');
    }

    // ---- Period derivation ---------------------------------------------------

    public function test_quarter_bounds_are_the_last_complete_quarter_before_the_reference_date(): void
    {
        $cases = [
            '2026-09-05' => ['2026-04-01', '2026-06-30'],
            '2026-07-01' => ['2026-04-01', '2026-06-30'],
            '2026-06-30' => ['2026-01-01', '2026-03-31'],
            '2026-01-15' => ['2025-10-01', '2025-12-31'],
        ];

        foreach ($cases as $reference => [$start, $end]) {
            $period = ReportPeriod::derive('quarter', $reference);

            $this->assertSame($start, $period->startDate(), "start for {$reference}");
            $this->assertSame($end, $period->endDate(), "end for {$reference}");
        }

        $this->assertSame('T2 2026', ReportPeriod::derive('quarter', '2026-09-05')->label());
        $this->assertSame(['2026-08-01', '2026-08-31'], [
            ReportPeriod::derive('month', '2026-09-05')->startDate(),
            ReportPeriod::derive('month', '2026-09-05')->endDate(),
        ]);
        $this->assertSame(['2025-01-01', '2025-12-31'], [
            ReportPeriod::derive('year', '2026-09-05')->startDate(),
            ReportPeriod::derive('year', '2026-09-05')->endDate(),
        ]);
    }

    public function test_the_generated_row_carries_the_derived_bounds(): void
    {
        $portfolio = $this->portfolioWithData();
        Sanctum::actingAs($this->admin());

        Queue::fake();

        $this->generate($portfolio, ['period' => 'quarter', 'reference_date' => '2026-09-05'])
            ->assertStatus(202)
            ->assertJsonPath('data.period', 'quarter')
            ->assertJsonPath('data.period_start', '2026-04-01')
            ->assertJsonPath('data.period_end', '2026-06-30')
            ->assertJsonPath('data.status', PortfolioReport::STATUS_PENDING);

        Queue::assertPushed(GeneratePortfolioReportJob::class);
    }

    // ---- Generation ----------------------------------------------------------

    public function test_the_job_writes_a_real_pdf_and_completes_the_row(): void
    {
        $portfolio = $this->portfolioWithData();
        Sanctum::actingAs($this->admin());

        $this->generate($portfolio)->assertStatus(202);

        $report = PortfolioReport::query()->firstOrFail();

        $this->assertSame(PortfolioReport::STATUS_COMPLETED, $report->status);
        $this->assertNull($report->error);
        $this->assertNotNull($report->file_path);
        $this->assertNotNull($report->finished_at);
        $this->assertStringStartsWith('portfolio-reports/'.$portfolio->id.'/', $report->file_path);
        $this->assertStringEndsWith('.pdf', $report->file_path);

        Storage::disk($this->disk)->assertExists($report->file_path);

        $contents = Storage::disk($this->disk)->get($report->file_path);

        $this->assertStringStartsWith('%PDF', $contents);
        $this->assertGreaterThan(2000, strlen($contents));
        $this->assertSame(strlen($contents), (int) $report->file_size);
        $this->assertSame('rapport-'.$portfolio->slug.'-2026-04-01-2026-06-30.pdf', $report->filename);
    }

    public function test_the_summary_carries_the_figures_the_report_rests_on(): void
    {
        $portfolio = $this->portfolioWithData();
        Sanctum::actingAs($this->admin());

        $this->generate($portfolio)->assertStatus(202);

        $summary = PortfolioReport::query()->firstOrFail()->summary;

        $this->assertSame('Portefeuille Sahel', $summary['portfolio']['name']);
        $this->assertSame('EUR', $summary['portfolio']['currency']);
        $this->assertSame('T2 2026', $summary['period']['label']);
        $this->assertSame('2026-04-01', $summary['period']['start']);
        $this->assertSame('2026-06-30', $summary['period']['end']);

        $production = collect($summary['metrics'])->firstWhere('metric', 'production');
        $this->assertNotNull($production);
        // 10 measurements of 100 between 2026-04-01 and 2026-06-30.
        $this->assertSame(1000.0, (float) $production['value']);
        $this->assertNotNull($production['expected']);
        $this->assertNotNull($production['achievement_rate']);
        $this->assertCount(3, $production['points']);

        $revenue = collect($summary['metrics'])->firstWhere('metric', 'revenue');
        $this->assertSame('EUR', $revenue['unit']);

        $this->assertCount(1, $summary['assets']);
        $this->assertSame('Centrale de Kaolack', $summary['assets'][0]['name']);
        $this->assertSame('KAO-0001', $summary['assets'][0]['reference']);
        // capacity_unit is null on the asset: it resolves to the default of its type.
        $this->assertSame('MWc', $summary['assets'][0]['capacity_unit']);
        $this->assertSame('2026-06-29', $summary['assets'][0]['last_measurement_on']);

        $this->assertSame(1, $summary['data_quality']['assets_total']);
        $this->assertSame(1, $summary['data_quality']['assets_reporting']);
        $this->assertSame(0, $summary['data_quality']['assets_silent']);
        $this->assertSame(10, $summary['data_quality']['measurements_total']);
        $this->assertSame(0, $summary['data_quality']['imports']['count']);
    }

    /**
     * The property the whole lot exists for: a report is a snapshot. Correcting
     * a measurement afterwards must change what a NEW report would say and
     * leave the archived one exactly as it was signed.
     */
    public function test_the_stored_summary_does_not_move_when_a_measurement_is_corrected_afterwards(): void
    {
        $portfolio = $this->portfolioWithData();
        Sanctum::actingAs($this->admin());

        $this->generate($portfolio)->assertStatus(202);

        $report = PortfolioReport::query()->firstOrFail();
        $before = collect($report->summary['metrics'])->firstWhere('metric', 'production')['value'];

        $this->assertSame(1000.0, (float) $before);

        $corrected = AssetMetric::query()->where('metric', 'production')->orderBy('measured_on')->firstOrFail();
        $corrected->value = 100000;
        $corrected->save();

        $report->refresh();
        $after = collect($report->summary['metrics'])->firstWhere('metric', 'production')['value'];

        $this->assertSame((float) $before, (float) $after, 'the archived summary must not follow the database');

        // …and the correction really did land, so the assertion above is not vacuous.
        $live = app(PortfolioReportBuilder::class)->build($portfolio->fresh(), ReportPeriod::derive('quarter'));

        $this->assertSame(
            100900.0,
            (float) collect($live['metrics'])->firstWhere('metric', 'production')['value']
        );
    }

    public function test_regenerating_a_period_replaces_the_row_and_deletes_the_previous_file(): void
    {
        $portfolio = $this->portfolioWithData();
        Sanctum::actingAs($this->admin());

        $this->generate($portfolio)->assertStatus(202);

        $first = PortfolioReport::query()->firstOrFail();
        $firstPath = $first->file_path;

        Storage::disk($this->disk)->assertExists($firstPath);

        $this->generate($portfolio)->assertStatus(202);

        $this->assertDatabaseCount('portfolio_reports', 1);

        $second = PortfolioReport::query()->firstOrFail();

        $this->assertSame($first->id, $second->id, 'the same period must reuse its row');
        $this->assertSame(PortfolioReport::STATUS_COMPLETED, $second->status);
        $this->assertNotSame($firstPath, $second->file_path);

        Storage::disk($this->disk)->assertMissing($firstPath);
        Storage::disk($this->disk)->assertExists($second->file_path);
    }

    public function test_a_soft_deleted_report_of_the_same_period_is_reused_rather_than_duplicated(): void
    {
        $portfolio = $this->portfolioWithData();
        $period = ReportPeriod::derive('quarter');

        $deleted = PortfolioReport::factory()->forPortfolio($portfolio)->forPeriod($period)->create();
        $deleted->delete();

        Sanctum::actingAs($this->admin());
        Queue::fake();

        $this->generate($portfolio)->assertStatus(202);

        $this->assertDatabaseCount('portfolio_reports', 1);
        $this->assertSame($deleted->id, PortfolioReport::query()->firstOrFail()->id);
        $this->assertNull(PortfolioReport::query()->firstOrFail()->deleted_at);
    }

    public function test_a_generation_failure_leaves_a_failed_row_and_no_file(): void
    {
        $portfolio = $this->portfolioWithData();

        // The portfolio disappears under the job's feet: nothing to report on,
        // so the row must end `failed` rather than half-written.
        $report = PortfolioReport::factory()->forPortfolio($portfolio)->create();
        $portfolio->delete();

        (new GeneratePortfolioReportJob($report->id))->handle(app(PortfolioReportBuilder::class));

        $report->refresh();

        $this->assertSame(PortfolioReport::STATUS_FAILED, $report->status);
        $this->assertNotNull($report->error);
        $this->assertNull($report->file_path);
    }

    // ---- Reading and downloading ---------------------------------------------

    public function test_any_authenticated_user_can_list_and_filter_the_archive(): void
    {
        $portfolio = $this->portfolioWithData();
        $other = $this->portfolio();

        PortfolioReport::factory()->forPortfolio($portfolio)->completed()->create();
        PortfolioReport::factory()->forPortfolio($other)->forPeriod(ReportPeriod::derive('year'))->failed()->create();

        Sanctum::actingAs($this->member());

        $this->getJson('/api/portfolio-reports')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->postJson('/api/portfolio-reports/search', [
            'filters' => [['field' => 'status', 'operator' => '=', 'value' => 'completed']],
        ])->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_the_archive_cannot_be_written_through_orion(): void
    {
        $portfolio = $this->portfolioWithData();
        $report = PortfolioReport::factory()->forPortfolio($portfolio)->create();

        Sanctum::actingAs($this->admin());

        $this->postJson('/api/portfolio-reports', [
            'portfolio_id' => $portfolio->id,
            'title' => 'Forged',
            'period' => 'quarter',
            'period_start' => '2026-04-01',
            'period_end' => '2026-06-30',
        ])->assertStatus(403);

        $this->patchJson("/api/portfolio-reports/{$report->id}", ['title' => 'Rewritten'])
            ->assertStatus(403);
    }

    public function test_downloading_returns_409_while_the_report_is_not_completed(): void
    {
        $report = PortfolioReport::factory()->create();

        Sanctum::actingAs($this->member());

        $this->getJson("/api/portfolio-reports/{$report->id}/download")
            ->assertStatus(409)
            ->assertJsonPath('status', PortfolioReport::STATUS_PENDING);
    }

    public function test_downloading_returns_404_when_the_file_is_gone(): void
    {
        $report = PortfolioReport::factory()->completed('portfolio-reports/9/missing.pdf')->create();

        Sanctum::actingAs($this->member());

        $this->getJson("/api/portfolio-reports/{$report->id}/download")->assertStatus(404);
        $this->getJson('/api/portfolio-reports/999999/download')->assertStatus(404);
    }

    public function test_downloading_requires_authentication_and_then_streams_the_file(): void
    {
        $portfolio = $this->portfolioWithData();
        Sanctum::actingAs($this->admin());
        $this->generate($portfolio)->assertStatus(202);

        $report = PortfolioReport::query()->firstOrFail();

        $this->app['auth']->forgetGuards();
        $this->getJson("/api/portfolio-reports/{$report->id}/download")->assertStatus(401);

        // Reads are open in this domain: a plain member downloads the PDF.
        Sanctum::actingAs($this->member());

        $response = $this->get("/api/portfolio-reports/{$report->id}/download");
        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');

        $this->assertStringStartsWith('%PDF', $response->streamedContent());
    }

    public function test_the_private_file_path_never_appears_in_a_json_payload(): void
    {
        $portfolio = $this->portfolioWithData();
        Sanctum::actingAs($this->admin());

        $created = $this->generate($portfolio)->assertStatus(202);

        $report = PortfolioReport::query()->firstOrFail();
        $path = (string) $report->file_path;

        $this->assertNotSame('', $path);

        $payloads = [
            $created->getContent(),
            $this->getJson('/api/portfolio-reports')->assertOk()->getContent(),
            $this->getJson("/api/portfolio-reports/{$report->id}")->assertOk()->getContent(),
            $this->postJson('/api/portfolio-reports/search')->assertOk()->getContent(),
        ];

        foreach ($payloads as $index => $payload) {
            $this->assertStringNotContainsString('file_path', (string) $payload, "payload #{$index}");
            $this->assertStringNotContainsString($path, (string) $payload, "payload #{$index}");
        }

        $this->assertStringContainsString('download_url', (string) $payloads[0]);
    }

    // ---- Alerts (lot 3) ------------------------------------------------------

    public function test_the_alerts_section_is_omitted_when_the_alert_table_is_absent(): void
    {
        $portfolio = $this->portfolioWithData();

        $summary = app(PortfolioReportBuilder::class)->build($portfolio, ReportPeriod::derive('quarter'));

        if (! Schema::hasTable('asset_alerts')) {
            $this->assertArrayNotHasKey('alerts', $summary);

            return;
        }

        $this->assertArrayHasKey('alerts', $summary);
        $this->assertSame(['open', 'critical', 'warning'], array_keys($summary['alerts']));
    }
}
