<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\User;
use App\Services\Studio\Reports\LatencyHistogram;
use App\Services\Studio\Reports\MetricsRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Studio > Reports and /api/metrics: the counters of the middleware, their
 * flush into studio_metric_buckets, the purge, the report of the three
 * blocks and the Prometheus exposition behind its token.
 */
class ReportsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/studio/reports';

    protected function setUp(): void
    {
        parent::setUp();

        config(['studio.reports.enabled' => true]);
        $this->travelTo(now()->startOfMinute()->addSeconds(30));
    }

    public function test_the_latency_histogram_estimates_quantiles(): void
    {
        $this->assertSame(0, LatencyHistogram::bin(3));
        $this->assertSame(0, LatencyHistogram::bin(5));
        $this->assertSame(2, LatencyHistogram::bin(12.5));
        $this->assertSame(8, LatencyHistogram::bin(2500));
        $this->assertSame(9, LatencyHistogram::bin(9000));

        $this->assertNull(LatencyHistogram::quantile([], 0.5));
        $this->assertNull(LatencyHistogram::quantile(array_fill(0, 10, 0), 0.95));

        $counts = [0, 0, 90, 0, 0, 0, 0, 10, 0, 0];
        $this->assertSame(18.3, LatencyHistogram::quantile($counts, 0.5));
        $this->assertSame(750.0, LatencyHistogram::quantile($counts, 0.95));
        $this->assertSame(2500.0, LatencyHistogram::quantile([0, 0, 0, 0, 0, 0, 0, 0, 0, 4], 0.95));
    }

    public function test_a_request_is_counted_by_route_never_by_raw_path(): void
    {
        $this->getJson('/api/documents/some-slug-1234/secret.pdf');
        $this->getJson('/api/documents/another-slug-9/other.pdf');
        $this->getJson('/api/this/does/not/exist/42');

        $this->assertSame(0, Artisan::call('studio:metrics-flush', ['--all' => true]));

        $routes = DB::table('studio_metric_buckets')->where('bucket_start', '>', '1970-01-02')->pluck('route')->all();
        $this->assertContains('documents.serve', $routes);
        foreach ($routes as $route) {
            $this->assertStringNotContainsString('1234', $route);
            $this->assertStringNotContainsString('secret', $route);
            $this->assertStringNotContainsString('exist', $route);
        }
    }

    public function test_the_metrics_endpoints_are_not_recorded(): void
    {
        config(['studio.reports.token' => 'a-token']);
        $this->getJson('/api/metrics', ['Authorization' => 'Bearer a-token'])->assertOk();
        $this->signIn('admin');
        $this->getJson(self::URL)->assertOk();

        Artisan::call('studio:metrics-flush', ['--all' => true]);

        $routes = DB::table('studio_metric_buckets')->pluck('route')->all();
        $this->assertNotContains('metrics', $routes);
        $this->assertNotContains('studio.reports.show', $routes);
    }

    public function test_nothing_is_recorded_when_the_metrics_are_switched_off(): void
    {
        config(['studio.reports.enabled' => false]);

        $this->getJson('/api/documents/some-slug/file.pdf');
        $this->assertSame(0, Artisan::call('studio:metrics-flush', ['--all' => true]));

        $this->assertSame(0, DB::table('studio_metric_buckets')->count());
    }

    public function test_a_failure_of_the_recorder_never_fails_the_request(): void
    {
        $this->app->bind(MetricsRecorder::class, fn (): MetricsRecorder => new class extends MetricsRecorder
        {
            public function recordRequest(Request $request, int $status, float $milliseconds): void
            {
                throw new RuntimeException('the cache is down');
            }
        });

        $this->getJson('/api/documents/some-slug/file.pdf')->assertUnauthorized();
    }

    public function test_the_recording_adds_no_query_on_the_request_path(): void
    {
        $this->getJson('/api/this/does/not/exist');

        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->app->make(MetricsRecorder::class)->record('some.route', 200, 12.0);

        $this->assertSame([], DB::getQueryLog());
    }

    public function test_the_flush_adds_to_one_row_per_minute_and_never_counts_twice(): void
    {
        $recorder = $this->app->make(MetricsRecorder::class);
        $minute = now()->startOfMinute()->subMinute();

        $recorder->record('studio.advisor.index', 200, 12, $minute);
        $recorder->record('studio.advisor.index', 200, 30, $minute);
        $recorder->record('studio.advisor.index', 500, 700, $minute);
        $recorder->record('studio.advisor.index', 404, 3, $minute);

        $result = $recorder->flush();
        $this->assertSame(4, $result['requests']);
        $this->assertSame(0, $recorder->flush()['requests'], 'a second flush finds nothing');

        $recorder->record('studio.advisor.index', 200, 8, $minute);
        $this->assertSame(1, $recorder->flush()['requests']);

        $row = DB::table('studio_metric_buckets')->where('route', 'studio.advisor.index')->where('status_class', 2)->where('bucket_start', '>', '1970-01-02')->first();
        $this->assertSame(3, (int) $row->count);
        $this->assertSame(12 + 30 + 8, (int) $row->sum_ms);
        $this->assertSame(1, (int) $row->lat_1, 'the 8 ms request');
        $this->assertSame(1, (int) $row->lat_2, 'the 12 ms request');
        $this->assertSame(1, (int) $row->lat_3, 'the 30 ms request');

        $this->assertSame(3, (int) DB::table('studio_metric_buckets')->where('route', 'studio.advisor.index')->where('bucket_start', '>', '1970-01-02')->distinct()->count('status_class'));
        $total = DB::table('studio_metric_buckets')->where('route', 'studio.advisor.index')->where('status_class', 2)->where('bucket_start', '<', '1970-01-02')->first();
        $this->assertSame(3, (int) $total->count, 'the totals since the beginning');
    }

    public function test_the_current_minute_waits_for_the_next_flush(): void
    {
        $recorder = $this->app->make(MetricsRecorder::class);
        $recorder->record('studio.advisor.index', 200, 12);

        $this->assertSame(0, $recorder->flush()['requests']);
        $this->assertSame(1, $recorder->flush(true)['requests']);
    }

    public function test_the_purge_keeps_the_retention_and_the_totals(): void
    {
        config(['studio.reports.retention_days' => 14]);
        $this->bucket('old.route', now()->subDays(20), 2, 5);
        $this->bucket('recent.route', now()->subDays(3), 2, 5);
        $this->bucket('total.route', '1970-01-01 00:00:00+00', 2, 50);

        $this->assertSame(1, $this->app->make(MetricsRecorder::class)->purge());

        $this->assertSame(['recent.route', 'total.route'], DB::table('studio_metric_buckets')->orderBy('route')->pluck('route')->all());
    }

    public function test_the_command_is_scheduled_every_minute(): void
    {
        Artisan::call('schedule:list');

        $line = collect(explode("\n", Artisan::output()))->first(fn (string $line): bool => str_contains($line, 'studio:metrics-flush'));
        $this->assertNotNull($line);
        $this->assertMatchesRegularExpression('/\*\s+\*\s+\*\s+\*\s+\*/', $line);
    }

    public function test_only_an_administrator_reads_the_report(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();

        $this->signIn('user');
        $this->getJson(self::URL)->assertForbidden();
    }

    public function test_the_report_answers_the_three_blocks(): void
    {
        $this->signIn('admin');

        $response = $this->getJson(self::URL.'?period=1h')->assertOk()->assertJsonStructure(['data' => [
            'period', 'generated_at',
            'traffic' => ['available', 'enabled', 'granularity', 'since', 'totals' => [
                'requests', 'requests_per_minute', 'status' => ['2xx', '3xx', '4xx', '5xx'], 'error_rate_4xx', 'error_rate_5xx', 'avg_ms', 'p50_ms', 'p95_ms',
            ], 'series' => [['t', 'requests', 'errors_4xx', 'errors_5xx', 'p50_ms', 'p95_ms', 'avg_ms']], 'top' => ['by_count', 'by_p95', 'errors_5xx']],
            'database' => [
                'overview' => ['available', 'size_bytes', 'connections', 'max_connections', 'cache_hit_ratio', 'transactions_committed', 'transactions_rolled_back', 'deadlocks', 'temp_bytes'],
                'tables' => ['available', 'items'],
                'statements' => ['available', 'reason', 'items'],
            ],
            'jobs' => ['failed' => ['available', 'total', 'queues'], 'pending' => ['available', 'total', 'queues'], 'realtime' => ['available'], 'storage' => ['available', 'items']],
        ]]);

        $this->assertSame('1h', $response->json('data.period'));
        $this->assertCount(60, $response->json('data.traffic.series'));
        $this->assertTrue($response->json('data.database.overview.available'));
        $this->assertGreaterThan(0, $response->json('data.database.overview.size_bytes'));
        $this->assertTrue($response->json('data.database.tables.available'));
        $this->assertLessThanOrEqual(15, count($response->json('data.database.tables.items')));
        $this->assertTrue($response->json('data.jobs.realtime.available'));
        $this->assertTrue($response->json('data.jobs.storage.available'));

        $statements = $response->json('data.database.statements');
        if (! $statements['available']) {
            $this->assertContains($statements['reason'], ['extension_missing', 'not_loaded', 'insufficient_privilege', 'unsupported']);
        }
    }

    public function test_the_periods_set_the_series(): void
    {
        $this->signIn('admin');

        $this->assertCount(24, $this->getJson(self::URL)->assertOk()->json('data.traffic.series'));
        $this->assertCount(24, $this->getJson(self::URL.'?period=24h')->json('data.traffic.series'));
        $seven = $this->getJson(self::URL.'?period=7d')->assertOk();
        $this->assertCount(168, $seven->json('data.traffic.series'));
        $this->assertSame('hour', $seven->json('data.traffic.granularity'));
        $this->getJson(self::URL.'?period=1h')->assertJsonPath('data.traffic.granularity', 'minute');
        $this->getJson(self::URL.'?period=1y')->assertStatus(422);
    }

    public function test_the_traffic_is_summed_from_the_buckets(): void
    {
        $this->signIn('admin');
        $minute = now()->startOfMinute()->subMinutes(2);

        $this->bucket('items.index', $minute, 2, 100, [2 => 90, 7 => 10]);
        $this->bucket('items.index', $minute->copy()->subMinute(), 4, 20, [1 => 20]);
        $this->bucket('items.store', $minute, 5, 5, [0 => 5]);
        $this->bucket('old.route', now()->subDays(2), 2, 1000);
        $this->bucket('items.index', '1970-01-01 00:00:00+00', 2, 999999);

        $data = $this->getJson(self::URL.'?period=1h')->assertOk()->json('data.traffic');

        $totals = $data['totals'];
        $this->assertSame(125, $totals['requests']);
        $this->assertSame(['2xx' => 100, '3xx' => 0, '4xx' => 20, '5xx' => 5], $totals['status']);
        $this->assertEquals(16.0, $totals['error_rate_4xx']);
        $this->assertEquals(4.0, $totals['error_rate_5xx']);
        $this->assertSame(2.08, $totals['requests_per_minute']);
        $this->assertNotNull($totals['p50_ms']);
        $this->assertGreaterThan($totals['p50_ms'], $totals['p95_ms']);

        $point = collect($data['series'])->firstWhere('t', $minute->copy()->utc()->toIso8601ZuluString());
        $this->assertSame(105, $point['requests']);
        $this->assertSame(5, $point['errors_5xx']);

        $this->assertSame('items.index', $data['top']['by_count'][0]['route']);
        $this->assertSame(120, $data['top']['by_count'][0]['requests']);
        $this->assertSame(20, $data['top']['by_count'][0]['errors_4xx']);
        $this->assertNotContains('old.route', array_column($data['top']['by_count'], 'route'));
        $this->assertSame(['items.store'], array_column($data['top']['errors_5xx'], 'route'));
        $this->assertSame('items.index', $data['top']['by_p95'][0]['route']);
    }

    public function test_the_top_lists_hold_ten_routes_at_most(): void
    {
        $this->signIn('admin');
        foreach (range(1, 14) as $index) {
            $this->bucket('route.'.$index, now()->startOfMinute()->subMinute(), 5, $index, [3 => $index]);
        }

        $top = $this->getJson(self::URL.'?period=1h')->json('data.traffic.top');

        $this->assertCount(10, $top['by_count']);
        $this->assertCount(10, $top['by_p95']);
        $this->assertCount(10, $top['errors_5xx']);
        $this->assertSame('route.14', $top['by_count'][0]['route']);
    }

    public function test_failed_jobs_of_the_period_are_counted(): void
    {
        $this->signIn('admin');
        foreach ([['recent', now()->subMinutes(5)], ['recent', now()->subMinutes(10)], ['old', now()->subDays(3)]] as [$queue, $at]) {
            DB::table('failed_jobs')->insert([
                'uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => $queue,
                'payload' => '{}', 'exception' => 'boom', 'failed_at' => $at,
            ]);
        }

        $failed = $this->getJson(self::URL.'?period=1h')->json('data.jobs.failed');

        $this->assertSame(2, $failed['total']);
        $this->assertSame([['queue' => 'recent', 'failed' => 2]], $failed['queues']);
        $this->assertSame(3, $this->getJson(self::URL.'?period=7d')->json('data.jobs.failed.total'));
    }

    public function test_the_realtime_counters_are_the_ones_of_the_realtime_admin_endpoint(): void
    {
        $admin = $this->signIn('admin');
        $this->assertNotNull($admin);

        $viaReport = $this->getJson(self::URL)->json('data.jobs.realtime');
        $viaAdmin = $this->getJson('/realtime/v1/admin/outbox/stats')->assertOk()->json('data');

        foreach (['pending', 'failed', 'published', 'max_attempts'] as $key) {
            $this->assertSame($viaAdmin[$key], $viaReport[$key]);
        }
    }

    public function test_the_storage_buckets_are_sized_from_the_metadata_of_their_objects(): void
    {
        $this->signIn('admin');
        DB::table('storage_buckets')->insert(['id' => 'reports-bucket', 'name' => 'reports-bucket', 'public' => false, 'created_at' => now(), 'updated_at' => now()]);
        foreach ([1000, 2500] as $index => $size) {
            DB::table('storage_objects')->insert([
                'id' => (string) Str::uuid(), 'bucket_id' => 'reports-bucket', 'name' => "file-{$index}.bin",
                'metadata' => json_encode(['size' => $size]), 'version' => (string) Str::uuid(),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $items = collect($this->getJson(self::URL)->json('data.jobs.storage.items'));

        $bucket = $items->firstWhere('bucket', 'reports-bucket');
        $this->assertSame(3500, $bucket['bytes']);
        $this->assertSame(2, $bucket['objects']);
    }

    public function test_the_prometheus_endpoint_does_not_exist_without_a_token(): void
    {
        config(['studio.reports.token' => '']);

        $this->getJson('/api/metrics')->assertNotFound();
        $this->getJson('/api/metrics', ['Authorization' => 'Bearer '])->assertNotFound();
    }

    public function test_the_prometheus_endpoint_needs_the_bearer_token(): void
    {
        config(['studio.reports.token' => 'the-right-token']);

        $this->getJson('/api/metrics')->assertUnauthorized();
        $this->getJson('/api/metrics', ['Authorization' => 'Bearer the-wrong-token'])->assertUnauthorized();
        $this->getJson('/api/metrics?token=the-right-token')->assertUnauthorized();

        $this->signIn('admin');
        $this->getJson('/api/metrics')->assertUnauthorized();
    }

    public function test_the_prometheus_exposition_names_the_metrics_cleanly(): void
    {
        config(['studio.reports.token' => 'the-right-token']);
        $this->bucket('items.index', '1970-01-01 00:00:00+00', 2, 90, [2 => 90]);
        $this->bucket('items.index', '1970-01-01 00:00:00+00', 5, 10, [7 => 10]);
        $this->bucket('weird"route', '1970-01-01 00:00:00+00', 2, 1, [0 => 1]);

        $response = $this->getJson('/api/metrics', ['Authorization' => 'Bearer the-right-token'])->assertOk();

        $this->assertSame('text/plain; version=0.0.4; charset=utf-8', $response->headers->get('Content-Type'));
        $body = $response->getContent();
        $this->assertStringEndsWith("\n", $body);

        foreach ([
            '# TYPE supabase_laravel_http_requests_total counter',
            'supabase_laravel_http_requests_total{route="items.index",status_class="2xx"} 90',
            'supabase_laravel_http_requests_total{route="items.index",status_class="5xx"} 10',
            'supabase_laravel_http_requests_total{route="weird\\"route",status_class="2xx"} 1',
            '# TYPE supabase_laravel_http_request_duration_seconds histogram',
            'supabase_laravel_http_request_duration_seconds_bucket{le="+Inf"} 101',
            'supabase_laravel_http_request_duration_seconds_count 101',
            '# TYPE supabase_laravel_database_size_bytes gauge',
            'supabase_laravel_database_connections ',
            'supabase_laravel_database_transactions_total{result="committed"} ',
            'supabase_laravel_database_deadlocks_total ',
            'supabase_laravel_failed_jobs ',
            'supabase_laravel_realtime_outbox_changes{state="pending"} ',
        ] as $expected) {
            $this->assertStringContainsString($expected, $body);
        }

        foreach (explode("\n", trim($body)) as $line) {
            $this->assertMatchesRegularExpression('/^(#.*|[a-z_]+(\{.*\})? -?[0-9.]+)$/', $line);
        }
    }

    /**
     * @param  array<int, int>  $bins
     */
    private function bucket(string $route, mixed $start, int $class, int $count, array $bins = []): void
    {
        $row = [
            'bucket_start' => is_string($start) ? $start : $start->copy()->utc()->format('Y-m-d H:i:sP'),
            'route' => $route,
            'status_class' => $class,
            'count' => $count,
            'sum_ms' => $count * 20,
        ];
        foreach (LatencyHistogram::columns() as $bin => $column) {
            $row[$column] = $bins[$bin] ?? 0;
        }

        DB::table('studio_metric_buckets')->insert($row);
    }

    private function signIn(string $role): User
    {
        Role::findOrCreate($role, 'api');
        $user = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $user->assignRole($role);
        Sanctum::actingAs($user);

        return $user;
    }
}
