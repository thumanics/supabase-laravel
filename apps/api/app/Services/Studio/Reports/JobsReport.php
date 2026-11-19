<?php

declare(strict_types=1);

namespace App\Services\Studio\Reports;

use App\Services\Studio\DatabaseProbe;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use SupabaseLaravel\Realtime\Outbox\OutboxRepository;
use Throwable;

/**
 * Jobs, realtime and storage figures for Studio > Reports and /api/metrics.
 * The realtime counters are the ones of the realtime admin endpoint
 * (OutboxRepository::stats(), GET /realtime/v1/admin/outbox/stats). Each
 * block reports itself unavailable instead of failing the page.
 */
class JobsReport
{
    public const BUCKETS = 10;

    public function __construct(private readonly DatabaseProbe $probe) {}

    /**
     * @return array<string, mixed>
     */
    public function report(Carbon $since): array
    {
        return [
            'failed' => $this->failed($since),
            'pending' => $this->pending(),
            'realtime' => $this->realtime(),
            'storage' => $this->storage(),
        ];
    }

    /**
     * Failed jobs since `$since` (all of them without it), and the queues
     * they came from.
     *
     * @return array<string, mixed>
     */
    public function failed(?Carbon $since): array
    {
        $where = $since === null ? '' : 'where failed_at >= ?';
        $bindings = $since === null ? [] : [$since->copy()->utc()->format('Y-m-d H:i:sP')];

        try {
            $rows = $this->probe->rows(
                "select queue, count(*) as failed from failed_jobs {$where} group by queue order by count(*) desc, queue limit 20",
                $bindings,
                $this->timeout(),
            );
        } catch (Throwable $e) {
            return ['available' => false, 'reason' => $this->probe->reason($e), 'total' => 0, 'queues' => []];
        }

        return [
            'available' => true,
            'reason' => null,
            'total' => array_sum(array_map(static fn (object $row): int => (int) $row->failed, $rows)),
            'queues' => array_map(static fn (object $row): array => [
                'queue' => (string) DatabaseProbe::clean((string) $row->queue),
                'failed' => (int) $row->failed,
            ], $rows),
        ];
    }

    /**
     * Jobs waiting per queue: the `jobs` table for the database driver, the
     * size of the queues of config studio.reports.queues otherwise.
     *
     * @return array<string, mixed>
     */
    public function pending(): array
    {
        $driver = (string) config('queue.connections.'.config('queue.default').'.driver', config('queue.default'));

        try {
            if ($driver === 'database') {
                $rows = $this->probe->rows(
                    'select queue, count(*) as pending, count(reserved_at) as reserved from jobs group by queue order by queue limit 50',
                    [],
                    $this->timeout(),
                );
                $items = array_map(static fn (object $row): array => [
                    'queue' => (string) DatabaseProbe::clean((string) $row->queue),
                    'pending' => (int) $row->pending - (int) $row->reserved,
                    'reserved' => (int) $row->reserved,
                ], $rows);
            } else {
                $items = [];
                foreach ((array) config('studio.reports.queues', ['default']) as $queue) {
                    $size = (int) Queue::size((string) $queue);
                    if ($size > 0 || $queue === 'default') {
                        $items[] = ['queue' => (string) $queue, 'pending' => $size, 'reserved' => null];
                    }
                }
            }
        } catch (Throwable $e) {
            return ['available' => false, 'reason' => $this->probe->reason($e), 'driver' => $driver, 'total' => 0, 'queues' => []];
        }

        return [
            'available' => true,
            'reason' => null,
            'driver' => $driver,
            'total' => array_sum(array_column($items, 'pending')),
            'queues' => $items,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function realtime(): array
    {
        try {
            $stats = app(OutboxRepository::class)->stats();
        } catch (Throwable $e) {
            return ['available' => false, 'reason' => $this->probe->reason($e)];
        }

        return ['available' => true, 'reason' => null] + $stats;
    }

    /**
     * The biggest buckets of the storage package, from the metadata of their
     * objects (never a listing of the disk).
     *
     * @return array<string, mixed>
     */
    public function storage(): array
    {
        try {
            $rows = $this->probe->rows(<<<'SQL'
                select b.id as bucket, count(o.id) as objects,
                       coalesce(sum(case when o.metadata->>'size' ~ '^[0-9]{1,15}$' then (o.metadata->>'size')::bigint end), 0) as bytes
                from storage_buckets b
                left join storage_objects o on o.bucket_id = b.id
                group by b.id
                order by bytes desc, b.id
                limit 10
                SQL, [], $this->timeout());
        } catch (Throwable $e) {
            return ['available' => false, 'reason' => $this->probe->reason($e), 'items' => []];
        }

        return [
            'available' => true,
            'reason' => null,
            'items' => array_map(static fn (object $row): array => [
                'bucket' => (string) DatabaseProbe::clean((string) $row->bucket),
                'objects' => (int) $row->objects,
                'bytes' => (int) $row->bytes,
            ], $rows),
        ];
    }

    private function timeout(): int
    {
        return (int) config('studio.reports.timeout_ms', 5000);
    }
}
