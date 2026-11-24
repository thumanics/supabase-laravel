<?php

declare(strict_types=1);

namespace App\Platform\Usage;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectUsageDaily;
use App\Platform\PlatformLimits;
use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use App\Projects\ProjectUserGuard;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FileAttributes;
use Throwable;

/**
 * What a project used on one day, measured inside the project (its own
 * database) and written to `project_usage_daily` of the registry, with the
 * limits of the platform it goes over.
 *
 * - database size: `pg_database_size` of the project database, at collection time
 * - stored bytes: what its objects take on the storage disk (measured there,
 *   so what the rows say is not trusted; the sum of the rows when the disk
 *   cannot be listed), at collection time
 * - API requests: the per-minute counters of Studio > Reports
 *   (`studio_metric_buckets`) of the day: zero while the metrics brick is off
 * - realtime messages: the `realtime.send()` broadcasts created that day
 * - active users: distinct accounts with a session seen that day (auth
 *   sessions and browser sessions: an approximation, a session pruned before
 *   the collection is not counted)
 * - users: accounts of the project, at collection time
 *
 * A table that does not exist counts for zero. The collection also writes
 * the limit of accounts into the database of the project again
 * (ProjectUserGuard), should it have been removed or be out of date.
 */
class ProjectUsageCollector
{
    public function __construct(
        private readonly ProjectContext $context,
        private readonly ProjectRegistry $registry,
        private readonly PlatformLimits $limits,
        private readonly DatabaseManager $db,
        private readonly ProjectUserGuard $guard,
    ) {}

    public function collect(PlatformProject $project, ?Carbon $day = null): ProjectUsageDaily
    {
        $day = ($day ?? Carbon::now())->copy()->startOfDay();
        $usage = $this->measure($project, $day);

        $row = ProjectUsageDaily::query()->firstOrNew(['project_id' => $project->id, 'day' => $day->toDateString()]);
        $row->forceFill($usage + [
            'over_limits' => $this->limits->exceeded($this->limits->effective($project), $usage),
        ])->save();

        return $row;
    }

    /**
     * @return array{db_bytes: int, storage_bytes: int, api_requests: int, realtime_messages: int, active_users: int, users: int}
     */
    public function measure(PlatformProject $project, Carbon $day): array
    {
        $from = $day->copy()->startOfDay();
        $to = $from->copy()->addDay();

        $served = $this->registry->toProject($project);

        return $this->context->run($served, function () use ($from, $to, $served): array {
            $db = $this->db->connection();

            try {
                $max = $served->limits['max_users'] ?? null;
                $this->guard->install(is_int($max) ? $max : null);
            } catch (Throwable $e) {
                report($e);
            }

            $broadcasts = (string) config('realtime.broadcast.table', 'realtime_broadcasts');

            return [
                'db_bytes' => $this->scalar($db, null, 'select pg_database_size(current_database()) as value'),
                'storage_bytes' => $this->storedBytes($db),
                'api_requests' => $this->scalar($db, 'studio_metric_buckets', 'select coalesce(sum(count), 0) as value from studio_metric_buckets where bucket_start >= ? and bucket_start < ?', [$from, $to]),
                'realtime_messages' => preg_match('/\A[a-z_][a-z0-9_]*\z/', $broadcasts) === 1
                    ? $this->scalar($db, $broadcasts, "select count(*) as value from \"{$broadcasts}\" where created_at >= ? and created_at < ?", [$from, $to])
                    : 0,
                'active_users' => $this->activeUsers($db, $from, $to),
                'users' => $this->scalar($db, 'users', 'select count(*) as value from users'),
            ];
        });
    }

    /**
     * The bytes under `objects/` of the storage disk of the project (its own
     * root or prefix while it is served).
     */
    private function storedBytes(Connection $db): int
    {
        try {
            $total = 0;

            foreach (Storage::disk((string) config('supabase-storage.disk'))->getDriver()->listContents('objects', true) as $item) {
                if ($item instanceof FileAttributes) {
                    $total += (int) $item->fileSize();
                }
            }

            return $total;
        } catch (Throwable) {
            return $this->scalar($db, 'storage_objects', "select coalesce(sum((metadata->>'size')::bigint), 0) as value from storage_objects");
        }
    }

    private function activeUsers(Connection $db, Carbon $from, Carbon $to): int
    {
        $parts = [];
        $bindings = [];

        if ($db->getSchemaBuilder()->hasTable('auth_sessions')) {
            $parts[] = 'select user_id from auth_sessions where last_seen_at >= ? and last_seen_at < ?';
            array_push($bindings, $from, $to);
        }

        if ($db->getSchemaBuilder()->hasTable('sessions')) {
            $parts[] = 'select user_id from sessions where user_id is not null and last_activity >= ? and last_activity < ?';
            array_push($bindings, $from->getTimestamp(), $to->getTimestamp());
        }

        if ($parts === []) {
            return 0;
        }

        $row = $db->selectOne('select count(distinct user_id) as value from ('.implode(' union ', $parts).') seen', $bindings);

        return (int) ($row->value ?? 0);
    }

    /**
     * @param  list<mixed>  $bindings
     */
    private function scalar(Connection $db, ?string $table, string $sql, array $bindings = []): int
    {
        if ($table !== null && ! $db->getSchemaBuilder()->hasTable($table)) {
            return 0;
        }

        $row = $db->selectOne($sql, $bindings);

        return max(0, (int) ($row->value ?? 0));
    }
}
