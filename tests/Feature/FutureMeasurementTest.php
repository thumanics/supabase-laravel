<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetAlert;
use App\Models\AssetMetric;
use App\Models\MetricImport;
use App\Models\Portfolio;
use App\Models\User;
use App\Services\Alerts\AssetAlertEvaluator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A measurement records something that already happened, so it cannot be dated
 * in the future — and this is not pedantry about data hygiene.
 *
 * A single row mistyped `2030` instead of `2026` becomes that asset's most
 * recent measurement, so the asset looks like it just reported, so its
 * `missing_data` alert never fires. The fund then believes an operator is
 * reporting for as long as the wrong date stays in the future. That is the
 * failure this rule exists to prevent, and the last test here reproduces it.
 *
 * The bound is enforced in the manual-entry request AND in the CSV importer,
 * both reading `AssetMetric::latestAcceptableDate()`, because a date a
 * spreadsheet is refused for must be refused when it is typed by hand too.
 */
class FutureMeasurementTest extends TestCase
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

    private function admin(): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'otp_enabled' => false,
            'is_blocked' => false,
        ]);
        $user->assignRole('admin');

        return $user;
    }

    private function asset(array $overrides = []): Asset
    {
        return Asset::factory()->operational()->create(array_merge([
            'portfolio_id' => Portfolio::factory()->create(['currency' => 'EUR'])->id,
            'name' => 'Kayes Solar',
            'expected_annual_production' => 3650,
        ], $overrides));
    }

    /**
     * @param  list<string>  $lines
     */
    private function upload(Asset $asset, array $lines): TestResponse
    {
        $file = UploadedFile::fake()->createWithContent(
            'production.csv',
            implode("\n", $lines)."\n"
        );

        return $this->post(
            "/api/assets/{$asset->id}/metrics/import",
            ['file' => $file],
            ['Accept' => 'application/json']
        );
    }

    // ---- Manual entry -------------------------------------------------------

    public function test_a_measurement_dated_years_ahead_is_refused(): void
    {
        $asset = $this->asset();
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/asset-metrics', [
            'asset_id' => $asset->id,
            'metric' => 'production',
            'measured_on' => CarbonImmutable::now()->addYears(4)->format('Y-m-d'),
            'value' => 42,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('measured_on');

        $this->assertDatabaseCount('asset_metrics', 0);
    }

    public function test_a_measurement_dated_today_is_accepted(): void
    {
        $asset = $this->asset();
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/asset-metrics', [
            'asset_id' => $asset->id,
            'metric' => 'production',
            'measured_on' => CarbonImmutable::now()->format('Y-m-d'),
            'value' => 42,
        ])->assertStatus(201);

        $this->assertDatabaseCount('asset_metrics', 1);
    }

    public function test_the_tolerance_covers_a_clock_a_timezone_ahead(): void
    {
        // The bound is today + `assets.max_future_days`, so an operator whose
        // clock is a day ahead is not refused. Anything past it is.
        config(['assets.max_future_days' => 1]);

        $asset = $this->asset();
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/asset-metrics', [
            'asset_id' => $asset->id,
            'metric' => 'production',
            'measured_on' => CarbonImmutable::now()->addDay()->format('Y-m-d'),
            'value' => 42,
        ])->assertStatus(201);

        $this->postJson('/api/asset-metrics', [
            'asset_id' => $asset->id,
            'metric' => 'production',
            'measured_on' => CarbonImmutable::now()->addDays(2)->format('Y-m-d'),
            'value' => 42,
        ])->assertStatus(422);

        $this->assertDatabaseCount('asset_metrics', 1);
    }

    // ---- CSV import ---------------------------------------------------------

    public function test_the_importer_rejects_the_future_row_and_keeps_the_others(): void
    {
        $asset = $this->asset();
        Sanctum::actingAs($this->admin());

        $mistyped = CarbonImmutable::now()->addYears(4)->format('Y-m-d');

        $this->upload($asset, [
            'measured_on,metric,value',
            '2026-01-01,production,10',
            "{$mistyped},production,11",
            '2026-01-02,production,12',
        ])->assertStatus(202);

        // A bad line never costs the operator the good ones.
        $this->assertSame(2, AssetMetric::query()->count());
        $this->assertDatabaseMissing('asset_metrics', ['measured_on' => $mistyped]);

        $import = MetricImport::query()->latest('id')->firstOrFail();

        $this->assertSame(1, (int) $import->rows_rejected);
        $this->assertSame(2, (int) $import->rows_imported);

        $errors = collect($import->errors ?? []);
        $this->assertTrue(
            $errors->contains(fn ($e) => ($e['column'] ?? null) === 'measured_on'),
            'The rejection must name the column the operator has to fix.'
        );
    }

    // ---- Why the rule exists ------------------------------------------------

    public function test_a_mistyped_year_can_no_longer_silence_the_missing_data_alert(): void
    {
        $today = CarbonImmutable::now()->startOfDay();

        $asset = $this->asset();
        Sanctum::actingAs($this->admin());

        // The asset reported normally, then went quiet six months ago.
        AssetMetric::create([
            'asset_id' => $asset->id,
            'metric' => 'production',
            'measured_on' => $today->subMonths(6)->format('Y-m-d'),
            'value' => 10,
            'unit' => 'MWh',
            'source' => 'manual',
        ]);

        // An operator then uploads a file whose year column is wrong. Before the
        // bound existed this row landed, became the latest measurement, and the
        // asset stopped looking silent.
        $this->upload($asset, [
            'measured_on,metric,value',
            $today->addYears(4)->format('Y-m-d').',production,11',
        ])->assertStatus(202);

        $this->assertSame(
            $today->subMonths(6)->format('Y-m-d'),
            (string) DB::table('asset_metrics')
                ->where('asset_id', $asset->id)
                ->max('measured_on'),
            'The refused row must not become the latest measurement.'
        );

        app(AssetAlertEvaluator::class)->evaluate($asset->fresh());

        $alert = AssetAlert::query()
            ->where('asset_id', $asset->id)
            ->where('type', 'missing_data')
            ->whereNull('resolved_at')
            ->first();

        $this->assertNotNull(
            $alert,
            'An asset silent for six months must be flagged, whatever a bad upload claimed.'
        );
    }
}
