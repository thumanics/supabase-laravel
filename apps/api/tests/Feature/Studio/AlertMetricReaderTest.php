<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\LogDrain;
use App\Services\Studio\Alerts\MetricCatalogue;
use App\Services\Studio\Alerts\MetricReader;
use App\Services\Studio\DatabaseBackups;
use App\Services\Studio\Reports\DatabaseReport;
use App\Services\Studio\Reports\JobsReport;
use App\Services\Studio\Reports\LatencyHistogram;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The real metric reader: traffic from studio_metric_buckets, jobs, drains,
 * the database figures and the counters that need samples.
 */
class AlertMetricReaderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_the_traffic_metrics_come_from_the_buckets_of_the_window(): void
    {
        $this->bucket(now()->subMinutes(2), 2, 90, [0 => 90]);
        $this->bucket(now()->subMinutes(2), 5, 5);
        $this->bucket(now()->subMinutes(2), 4, 5);
        $this->bucket(now()->subMinutes(30), 5, 1000);

        $reader = new MetricReader(...$this->services());

        $this->assertSame(5.0, $reader->read('api_5xx_rate', 10)['value']);
        $this->assertSame(5.0, $reader->read('api_4xx_rate', 10)['value']);
        $this->assertSame(10.0, $reader->read('api_requests_per_minute', 10)['value']);
        $this->assertSame('value', $reader->read('api_p95_latency_ms', 10)['status']);
    }

    public function test_without_traffic_the_rates_are_zero_and_the_latency_is_unknown(): void
    {
        $reader = new MetricReader(...$this->services());

        $this->assertSame(0.0, $reader->read('api_5xx_rate', 5)['value']);
        $this->assertSame(0.0, $reader->read('api_requests_per_minute', 5)['value']);
        $this->assertSame('unknown', $reader->read('api_p95_latency_ms', 5)['status']);

        config(['studio.reports.enabled' => false]);
        $this->assertSame('unknown', (new MetricReader(...$this->services()))->read('api_5xx_rate', 5)['status']);
    }

    public function test_failed_jobs_are_counted_over_the_window(): void
    {
        foreach ([now()->subMinutes(2), now()->subMinutes(3), now()->subHours(2)] as $at) {
            DB::table('failed_jobs')->insert(['uuid' => (string) Str::uuid(), 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => $at]);
        }

        $this->assertSame(2.0, (new MetricReader(...$this->services()))->read('failed_jobs', 15)['value']);
    }

    public function test_the_database_metrics_have_a_value(): void
    {
        $reader = new MetricReader(...$this->services());

        foreach (['db_connections_percent', 'db_size_gb', 'pending_jobs_max', 'realtime_outbox_pending'] as $metric) {
            $this->assertSame('value', $reader->read($metric, 5)['status'], $metric);
        }
    }

    public function test_the_replica_does_not_apply_without_one_and_drains_without_drains(): void
    {
        $reader = new MetricReader(...$this->services());

        $this->assertSame('na', $reader->read('replica_lag_seconds', 5)['status']);
        $this->assertSame('na', $reader->read('log_drain_failures', 5)['status']);

        LogDrain::query()->create(['name' => 'a', 'type' => 'http', 'enabled' => true, 'sources' => ['application'], 'min_level' => 'info', 'settings' => [], 'consecutive_failures' => 4]);
        LogDrain::query()->create(['name' => 'b', 'type' => 'http', 'enabled' => true, 'sources' => ['application'], 'min_level' => 'info', 'settings' => [], 'consecutive_failures' => 9]);
        LogDrain::query()->create(['name' => 'c', 'type' => 'http', 'enabled' => false, 'sources' => ['application'], 'min_level' => 'info', 'settings' => [], 'consecutive_failures' => 50]);

        $this->assertSame(9.0, (new MetricReader(...$this->services()))->read('log_drain_failures', 5)['value']);
    }

    public function test_the_age_of_the_last_backup_is_unknown_without_any(): void
    {
        $this->assertSame('unknown', (new MetricReader(...$this->services()))->read('backup_age_hours', 5)['status']);
    }

    public function test_deadlocks_need_two_samples(): void
    {
        Carbon::setTestNow(Carbon::now());

        $first = (new MetricReader(...$this->services()))->read('db_deadlocks', 10, true);
        $this->assertSame('unknown', $first['status']);

        Carbon::setTestNow(Carbon::now()->addMinute());
        $second = (new MetricReader(...$this->services()))->read('db_deadlocks', 10, true);
        $this->assertSame('value', $second['status']);
        $this->assertSame(0.0, $second['value']);
    }

    public function test_every_metric_of_the_catalogue_is_answered_without_throwing(): void
    {
        $reader = new MetricReader(...$this->services());

        foreach (MetricCatalogue::keys() as $key) {
            $this->assertContains($reader->read($key, 5)['status'], ['value', 'unknown', 'na'], $key);
        }

        $this->assertSame('unknown', $reader->read('nope', 5)['status']);
    }

    /**
     * @return array<string, object>
     */
    private function services(): array
    {
        return [
            'database' => app(DatabaseReport::class),
            'jobs' => app(JobsReport::class),
            'backups' => app(DatabaseBackups::class),
        ];
    }

    /**
     * @param  array<int, int>  $bins
     */
    private function bucket(Carbon $start, int $class, int $count, array $bins = []): void
    {
        $row = [
            'bucket_start' => $start->copy()->utc()->startOfMinute()->format('Y-m-d H:i:sP'),
            'route' => 'route.'.$class.'.'.$start->getTimestamp().'.'.$count,
            'status_class' => $class,
            'count' => $count,
            'sum_ms' => $count * 20,
        ];
        foreach (LatencyHistogram::columns() as $bin => $column) {
            $row[$column] = $bins[$bin] ?? 0;
        }

        DB::table('studio_metric_buckets')->insert($row);
    }
}
