<?php

namespace Tests\Feature;

use App\Jobs\ImportAssetMetricsJob;
use App\Models\Asset;
use App\Models\AssetMetric;
use App\Models\MetricImport;
use App\Models\Portfolio;
use App\Models\User;
use App\Services\Metrics\MetricImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Contract of the ingestion pipeline: POST /api/assets/{asset}/metrics/import.
 *
 * The queue connection is `sync` under phpunit, so every test that does not
 * fake the bus runs the real parse inside the request and asserts on what
 * actually landed in `asset_metrics` — including the property the whole feature
 * rests on: re-importing the same file updates, it never duplicates.
 */
class MetricImportTest extends TestCase
{
    use RefreshDatabase;

    private string $disk;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);

        $this->disk = (string) config('uploads.disk', 'temporaryDirectory');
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

    private function asset(string $status = 'operational', ?Portfolio $portfolio = null, array $overrides = []): Asset
    {
        return Asset::factory()->withStatus($status)->create(array_merge([
            'portfolio_id' => ($portfolio ?? Portfolio::factory()->create())->id,
        ], $overrides));
    }

    /**
     * @param  list<string>  $lines
     */
    private function file(array $lines, string $name = 'production.csv'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, implode("\n", $lines)."\n");
    }

    private function upload(Asset $asset, UploadedFile $file, array $payload = []): TestResponse
    {
        return $this->post(
            "/api/assets/{$asset->id}/metrics/import",
            array_merge(['file' => $file], $payload),
            ['Accept' => 'application/json']
        );
    }

    // ---- Authorization and preconditions ------------------------------------

    public function test_uploading_requires_an_administrator(): void
    {
        $asset = $this->asset();
        Sanctum::actingAs($this->member());

        $this->upload($asset, $this->file(['measured_on,metric,value', '2026-01-01,production,10']))
            ->assertStatus(403);

        $this->assertDatabaseCount('metric_imports', 0);
    }

    public function test_uploading_requires_authentication(): void
    {
        $asset = $this->asset();

        $this->upload($asset, $this->file(['measured_on,metric,value', '2026-01-01,production,10']))
            ->assertStatus(401);
    }

    public function test_an_asset_that_does_not_report_measurements_is_refused(): void
    {
        $asset = $this->asset('planned');
        Sanctum::actingAs($this->admin());

        $this->upload($asset, $this->file(['measured_on,metric,value', '2026-01-01,production,10']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('asset');

        $this->assertDatabaseCount('metric_imports', 0);
        $this->assertDatabaseCount('asset_metrics', 0);
    }

    public function test_a_file_that_is_not_a_csv_is_refused(): void
    {
        $asset = $this->asset();
        Sanctum::actingAs($this->admin());

        $this->upload($asset, UploadedFile::fake()->create('numbers.xlsx', 4))
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');
    }

    public function test_an_import_row_cannot_be_created_through_the_orion_resource(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/metric-imports', ['filename' => 'forged.csv'])->assertStatus(403);
        $this->assertDatabaseCount('metric_imports', 0);
    }

    public function test_the_upload_answers_202_and_queues_the_parse(): void
    {
        Bus::fake();

        $asset = $this->asset();
        Sanctum::actingAs($this->admin());

        $response = $this->upload($asset, $this->file(['measured_on,metric,value', '2026-01-01,production,10']))
            ->assertStatus(202)
            ->assertJsonPath('data.status', MetricImport::STATUS_PENDING)
            ->assertJsonPath('data.filename', 'production.csv')
            ->assertJsonPath('data.source', 'csv_import');

        $importId = $response->json('data.id');

        Bus::assertDispatched(
            ImportAssetMetricsJob::class,
            fn (ImportAssetMetricsJob $job): bool => $job->metricImportId === $importId
        );

        // The file waits on a PRIVATE disk, never a public one.
        $import = MetricImport::findOrFail($importId);
        Storage::disk($this->disk)->assertExists($import->stored_path);
        $this->assertNull($response->json('data.stored_path'));
    }

    // ---- The parse ----------------------------------------------------------

    public function test_a_good_file_imports_every_row_with_its_provenance(): void
    {
        $asset = $this->asset();
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $response = $this->upload($asset, $this->file([
            'measured_on,metric,value',
            '2026-01-01,production,120.5',
            '2026-01-02,production,130',
            '2026-01-03,production,140',
        ]))->assertStatus(202);

        $import = MetricImport::findOrFail($response->json('data.id'));

        $this->assertSame(MetricImport::STATUS_COMPLETED, $import->status);
        $this->assertSame([3, 3, 0, 0], [$import->rows_total, $import->rows_imported, $import->rows_updated, $import->rows_rejected]);
        $this->assertNull($import->errors);
        $this->assertNotNull($import->started_at);
        $this->assertNotNull($import->finished_at);

        $this->assertSame(3, AssetMetric::query()->count());

        $first = AssetMetric::query()->where('measured_on', '2026-01-01')->firstOrFail();
        $this->assertSame('120.5000', $first->value);
        $this->assertSame('MWh', $first->unit);
        $this->assertSame('csv_import', $first->source);
        $this->assertSame($import->id, $first->metric_import_id);
        $this->assertSame($admin->id, $first->created_by);

        // A completed import has no reason to keep the operator's file.
        $import->refresh();
        $this->assertNull($import->stored_path);
    }

    public function test_a_semicolon_file_with_a_bom_european_dates_and_spaced_numbers_is_understood(): void
    {
        $asset = $this->asset();
        Sanctum::actingAs($this->admin());

        $content = "\u{FEFF}Measured_On;Metric;Value\n15/03/2026;production;1 234,56\n16/03/2026;production;2.000,25\n";

        $response = $this->upload($asset, UploadedFile::fake()->createWithContent('export.csv', $content))
            ->assertStatus(202);

        $import = MetricImport::findOrFail($response->json('data.id'));

        $this->assertSame(MetricImport::STATUS_COMPLETED, $import->status, json_encode($import->errors));
        $this->assertSame(2, $import->rows_imported);
        $this->assertSame(
            ['1234.5600', '2000.2500'],
            AssetMetric::query()->orderBy('measured_on')->pluck('value')->all()
        );
        $this->assertSame(
            ['2026-03-15', '2026-03-16'],
            AssetMetric::query()->orderBy('measured_on')->get()->map(fn ($m) => $m->measured_on->format('Y-m-d'))->all()
        );
    }

    public function test_the_metric_and_unit_may_come_from_the_request_when_the_file_has_no_such_column(): void
    {
        $asset = $this->asset();
        Sanctum::actingAs($this->admin());

        $response = $this->upload(
            $asset,
            $this->file(['measured_on,value', '2026-01-01,4', '2026-01-02,6']),
            ['metric' => 'downtime', 'unit' => 'hours']
        )->assertStatus(202);

        $import = MetricImport::findOrFail($response->json('data.id'));

        $this->assertSame(2, $import->rows_imported);
        $this->assertSame(['downtime', 'downtime'], AssetMetric::query()->pluck('metric')->all());
        $this->assertSame(['hours', 'hours'], AssetMetric::query()->pluck('unit')->all());
    }

    public function test_reimporting_the_same_file_updates_instead_of_duplicating(): void
    {
        $asset = $this->asset();
        Sanctum::actingAs($this->admin());

        $lines = [
            'measured_on,metric,value',
            '2026-01-01,production,10',
            '2026-01-02,production,20',
            '2026-01-03,production,30',
        ];

        $first = MetricImport::findOrFail(
            $this->upload($asset, $this->file($lines))->assertStatus(202)->json('data.id')
        );

        $this->assertSame([3, 0], [$first->rows_imported, $first->rows_updated]);
        $this->assertSame(3, AssetMetric::query()->count());

        $corrected = $lines;
        $corrected[2] = '2026-01-02,production,25';

        $second = MetricImport::findOrFail(
            $this->upload($asset, $this->file($corrected))->assertStatus(202)->json('data.id')
        );

        $this->assertSame(3, AssetMetric::query()->count(), 'the unique key must have collapsed the re-import');
        $this->assertSame([0, 3], [$second->rows_imported, $second->rows_updated]);

        $updated = AssetMetric::query()->where('measured_on', '2026-01-02')->firstOrFail();
        $this->assertSame('25.0000', $updated->value);
        $this->assertSame($second->id, $updated->metric_import_id);
    }

    public function test_a_day_repeated_inside_the_same_file_is_collapsed_not_duplicated(): void
    {
        $asset = $this->asset();
        Sanctum::actingAs($this->admin());

        $this->upload($asset, $this->file([
            'measured_on,metric,value',
            '2026-01-01,production,10',
            '2026-01-01,production,11',
        ]))->assertStatus(202);

        $this->assertSame(1, AssetMetric::query()->count());
        $this->assertSame('11.0000', AssetMetric::query()->firstOrFail()->value);
    }

    // ---- Row rejections -----------------------------------------------------

    public function test_bad_rows_are_rejected_with_their_line_number_and_the_rest_still_imports(): void
    {
        $asset = $this->asset();
        Sanctum::actingAs($this->admin());

        $response = $this->upload($asset, $this->file([
            'measured_on,metric,value',
            '2026-01-01,production,10',
            '2026-01-02,moonlight,10',
            'not-a-date,production,10',
            '2026-01-04,production,abc',
            '2026-01-05,availability,130',
            '2026-01-06,production,60',
        ]))->assertStatus(202);

        $import = MetricImport::findOrFail($response->json('data.id'));

        $this->assertSame(MetricImport::STATUS_COMPLETED, $import->status);
        $this->assertSame(6, $import->rows_total);
        $this->assertSame(2, $import->rows_imported);
        $this->assertSame(4, $import->rows_rejected);
        $this->assertSame(2, AssetMetric::query()->count());

        $errors = collect($import->errors);
        $this->assertSame([3, 4, 5, 6], $errors->pluck('line')->all());
        $this->assertSame(['metric', 'measured_on', 'value', 'value'], $errors->pluck('column')->all());
        $this->assertStringContainsString('moonlight', $errors[0]['message']);
    }

    public function test_the_reported_errors_are_capped(): void
    {
        config(['assets.import.max_reported_errors' => 2]);

        $asset = $this->asset();
        Sanctum::actingAs($this->admin());

        $lines = ['measured_on,metric,value'];
        for ($day = 1; $day <= 5; $day++) {
            $lines[] = sprintf('2026-01-%02d,moonlight,10', $day);
        }

        $import = MetricImport::findOrFail(
            $this->upload($asset, $this->file($lines))->assertStatus(202)->json('data.id')
        );

        $this->assertSame(5, $import->rows_rejected);
        $this->assertCount(2, $import->errors);
    }

    public function test_a_reference_pointing_at_another_portfolio_is_refused(): void
    {
        $portfolio = Portfolio::factory()->create();
        $other = Portfolio::factory()->create();

        $target = $this->asset('operational', $portfolio, ['reference' => 'SITE-A1']);
        $sibling = $this->asset('operational', $portfolio, ['reference' => 'SITE-A2']);
        $foreign = $this->asset('operational', $other, ['reference' => 'SITE-B1']);

        Sanctum::actingAs($this->admin());

        $response = $this->upload($target, $this->file([
            'measured_on,metric,value,reference',
            '2026-01-01,production,10,',
            '2026-01-02,production,20,SITE-A2',
            '2026-01-03,production,30,SITE-B1',
            '2026-01-04,production,40,SITE-ZZ',
        ]))->assertStatus(202);

        $import = MetricImport::findOrFail($response->json('data.id'));

        $this->assertSame(2, $import->rows_imported);
        $this->assertSame(2, $import->rows_rejected);

        $this->assertSame(1, AssetMetric::query()->where('asset_id', $target->id)->count());
        $this->assertSame(1, AssetMetric::query()->where('asset_id', $sibling->id)->count());
        $this->assertSame(0, AssetMetric::query()->where('asset_id', $foreign->id)->count());

        $errors = collect($import->errors);
        $this->assertSame([4, 5], $errors->pluck('line')->all());
        $this->assertStringContainsString('another portfolio', $errors[0]['message']);
        $this->assertStringContainsString('Unknown asset reference', $errors[1]['message']);
    }

    // ---- File-level failures ------------------------------------------------

    public function test_a_file_over_the_row_cap_fails_cleanly_and_writes_nothing(): void
    {
        config(['assets.import.max_rows' => 2]);

        $asset = $this->asset();
        Sanctum::actingAs($this->admin());

        $import = MetricImport::findOrFail(
            $this->upload($asset, $this->file([
                'measured_on,metric,value',
                '2026-01-01,production,10',
                '2026-01-02,production,20',
                '2026-01-03,production,30',
            ]))->assertStatus(202)->json('data.id')
        );

        $this->assertSame(MetricImport::STATUS_FAILED, $import->status);
        $this->assertSame(3, $import->rows_total);
        $this->assertSame(0, AssetMetric::query()->count());
        $this->assertStringContainsString('over the 2 allowed', $import->errors[0]['message']);

        // A failed import keeps the file so the operator can download it back.
        $this->assertNotNull($import->stored_path);
        Storage::disk($this->disk)->assertExists($import->stored_path);
    }

    public function test_a_file_without_the_mandatory_columns_fails(): void
    {
        $asset = $this->asset();
        Sanctum::actingAs($this->admin());

        $import = MetricImport::findOrFail(
            $this->upload($asset, $this->file(['site,comment', 'Kayes,nothing useful']))
                ->assertStatus(202)
                ->json('data.id')
        );

        $this->assertSame(MetricImport::STATUS_FAILED, $import->status);
        $this->assertStringContainsString('mandatory column', $import->errors[0]['message']);
    }

    // ---- The job itself -----------------------------------------------------

    public function test_the_job_parses_a_stored_fixture_when_run_directly(): void
    {
        $asset = $this->asset();
        $path = 'metric-imports/fixture.csv';

        Storage::disk($this->disk)->put($path, implode("\n", [
            'measured_on;metric;value',
            '01/02/2026;production;11',
            '02/02/2026;production;22',
        ]));

        $import = MetricImport::factory()->forAsset($asset)->create([
            'filename' => 'fixture.csv',
            'stored_path' => $path,
        ]);

        (new ImportAssetMetricsJob($import->id))->handle(app(MetricImporter::class));

        $import->refresh();

        $this->assertSame(MetricImport::STATUS_COMPLETED, $import->status, json_encode($import->errors));
        $this->assertSame(2, $import->rows_imported);
        $this->assertSame(
            ['2026-02-01', '2026-02-02'],
            AssetMetric::query()->orderBy('measured_on')->get()->map(fn ($m) => $m->measured_on->format('Y-m-d'))->all()
        );
        Storage::disk($this->disk)->assertMissing($path);
    }

    public function test_the_job_fails_the_row_when_the_stored_file_disappeared(): void
    {
        $import = MetricImport::factory()->create(['stored_path' => 'metric-imports/gone.csv']);

        (new ImportAssetMetricsJob($import->id))->handle(app(MetricImporter::class));

        $import->refresh();

        $this->assertSame(MetricImport::STATUS_FAILED, $import->status);
        $this->assertStringContainsString('no longer available', $import->errors[0]['message']);
    }

    // ---- Reading the audit trail --------------------------------------------

    public function test_any_authenticated_account_can_read_the_audit_trail(): void
    {
        MetricImport::factory()->completed(12, 3, 1)->create();

        Sanctum::actingAs($this->member());

        $response = $this->getJson('/api/metric-imports')->assertOk();

        $this->assertCount(1, $response->json('data'));
        $this->assertSame(MetricImport::STATUS_COMPLETED, $response->json('data.0.status'));
        $this->assertSame(12, $response->json('data.0.rows_imported'));
        $this->assertArrayNotHasKey('stored_path', $response->json('data.0'));
    }
}
