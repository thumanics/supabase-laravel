<?php

declare(strict_types=1);

namespace App\Services\Studio\Reports;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The current figures of Studio > Reports in the Prometheus text format
 * (version 0.0.4). The HTTP counters are the totals since the beginning (the
 * row of the epoch of studio_metric_buckets), so they only grow; everything
 * else is a gauge, or a counter of PostgreSQL. A block that cannot be read
 * is left out, never half written.
 */
class PrometheusExporter
{
    public const CONTENT_TYPE = 'text/plain; version=0.0.4; charset=utf-8';

    private const PREFIX = 'supabase_laravel_';

    /** @var list<string> */
    private array $lines = [];

    public function __construct(
        private readonly DatabaseReport $database,
        private readonly JobsReport $jobs,
    ) {}

    public function render(): string
    {
        $this->lines = [];

        $this->http();
        $this->databaseMetrics();
        $this->jobMetrics();

        return implode("\n", $this->lines)."\n";
    }

    private function http(): void
    {
        try {
            $rows = DB::select(
                'select b.route, b.status_class, b.count, b.sum_ms, '.implode(', ', array_map(static fn (string $column): string => 'b.'.$column, LatencyHistogram::columns())).
                ' from studio_metric_buckets b where b.bucket_start = ? order by b.route, b.status_class',
                [MetricsRecorder::EPOCH],
            );
        } catch (Throwable) {
            return;
        }

        $samples = [];
        $bins = array_fill(0, LatencyHistogram::BINS, 0);
        $sum = 0;

        foreach ($rows as $row) {
            $samples[] = [['route' => (string) $row->route, 'status_class' => $row->status_class.'xx'], (int) $row->count];
            $sum += (int) $row->sum_ms;
            foreach (LatencyHistogram::columns() as $bin => $column) {
                $bins[$bin] += (int) $row->{$column};
            }
        }

        $this->family('http_requests_total', 'counter', 'Requests of the API by route and status class.', $samples);

        $name = self::PREFIX.'http_request_duration_seconds';
        $this->lines[] = "# HELP {$name} Duration of the requests of the API.";
        $this->lines[] = "# TYPE {$name} histogram";
        $cumulative = 0;
        foreach (LatencyHistogram::bounds() as $index => $bound) {
            $cumulative += $bins[$index];
            $this->lines[] = $name.'_bucket'.$this->labels(['le' => $this->number($bound / 1000)]).' '.$cumulative;
        }
        $total = array_sum($bins);
        $this->lines[] = $name.'_bucket'.$this->labels(['le' => '+Inf']).' '.$total;
        $this->lines[] = $name.'_sum '.$this->number($sum / 1000);
        $this->lines[] = $name.'_count '.$total;
    }

    private function databaseMetrics(): void
    {
        $overview = $this->database->overview();
        if ($overview['available'] ?? false) {
            $this->family('database_size_bytes', 'gauge', 'Size of the database.', [[[], $overview['size_bytes']]]);
            $this->family('database_connections', 'gauge', 'Client connections to the server.', [[[], $overview['connections']]]);
            $this->family('database_connections_max', 'gauge', 'max_connections of the server.', [[[], $overview['max_connections']]]);
            if ($overview['cache_hit_ratio'] !== null) {
                $this->family('database_cache_hit_ratio', 'gauge', 'Share of the blocks read from the shared buffers.', [[[], $overview['cache_hit_ratio']]]);
            }
            $this->family('database_transactions_total', 'counter', 'Transactions of the database by result.', [
                [['result' => 'committed'], $overview['transactions_committed']],
                [['result' => 'rolled_back'], $overview['transactions_rolled_back']],
            ]);
            $this->family('database_deadlocks_total', 'counter', 'Deadlocks detected in the database.', [[[], $overview['deadlocks']]]);
            $this->family('database_temp_bytes_total', 'counter', 'Bytes written to temporary files.', [[[], $overview['temp_bytes']]]);
        }

        $tables = $this->database->tables();
        if ($tables['available'] ?? false) {
            $this->family('database_table_size_bytes', 'gauge', 'Total size (table, indexes, toast) of the biggest tables.', array_map(
                static fn (array $table): array => [['table' => $table['schema'].'.'.$table['table']], $table['total_bytes']],
                $tables['items'],
            ));
        }
    }

    private function jobMetrics(): void
    {
        $failed = $this->jobs->failed(null);
        if ($failed['available'] ?? false) {
            $this->family('failed_jobs', 'gauge', 'Jobs waiting in the failed jobs table.', [[[], $failed['total']]]);
        }

        $pending = $this->jobs->pending();
        if ($pending['available'] ?? false) {
            $this->family('queue_pending_jobs', 'gauge', 'Jobs waiting in a queue.', array_map(
                static fn (array $queue): array => [['queue' => $queue['queue']], $queue['pending']],
                $pending['queues'],
            ));
        }

        $realtime = $this->jobs->realtime();
        if ($realtime['available'] ?? false) {
            $this->family('realtime_outbox_changes', 'gauge', 'Changes of the realtime outbox by state.', [
                [['state' => 'pending'], $realtime['pending']],
                [['state' => 'failed'], $realtime['failed']],
                [['state' => 'published'], $realtime['published']],
            ]);
        }

        $storage = $this->jobs->storage();
        if ($storage['available'] ?? false) {
            $this->family('storage_bucket_bytes', 'gauge', 'Bytes stored per bucket (biggest buckets).', array_map(
                static fn (array $bucket): array => [['bucket' => $bucket['bucket']], $bucket['bytes']],
                $storage['items'],
            ));
            $this->family('storage_bucket_objects', 'gauge', 'Objects stored per bucket (biggest buckets).', array_map(
                static fn (array $bucket): array => [['bucket' => $bucket['bucket']], $bucket['objects']],
                $storage['items'],
            ));
        }
    }

    /**
     * @param  list<array{0: array<string, string>, 1: int|float}>  $samples
     */
    private function family(string $name, string $type, string $help, array $samples): void
    {
        if ($samples === []) {
            return;
        }

        $full = self::PREFIX.$name;
        $this->lines[] = "# HELP {$full} {$help}";
        $this->lines[] = "# TYPE {$full} {$type}";
        foreach ($samples as [$labels, $value]) {
            $this->lines[] = $full.$this->labels($labels).' '.$this->number($value);
        }
    }

    /**
     * @param  array<string, string>  $labels
     */
    private function labels(array $labels): string
    {
        if ($labels === []) {
            return '';
        }

        $pairs = [];
        foreach ($labels as $name => $value) {
            $pairs[] = $name.'="'.str_replace(['\\', "\n", '"'], ['\\\\', '\\n', '\\"'], $value).'"';
        }

        return '{'.implode(',', $pairs).'}';
    }

    private function number(int|float $value): string
    {
        return is_int($value) ? (string) $value : rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    }
}
