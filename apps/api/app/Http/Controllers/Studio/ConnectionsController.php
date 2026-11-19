<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Services\Studio\DatabaseProbe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Throwable;

/**
 * Studio > Connections: the sessions of the database (pg_stat_activity), and
 * the two actions an administrator may take on one of them.
 *
 * - GET  /api/studio/connections                       sessions, summary, filters
 * - POST /api/studio/connections/{pid}/cancel          pg_cancel_backend (stops the running query)
 * - POST /api/studio/connections/{pid}/terminate       pg_terminate_backend (closes the connection)
 *
 * The two writes need a recent authentication (auth.reauth) and are logged
 * (pid, role, application and the first 200 characters of the query, never
 * more). They are REFUSED for: the backend of the request itself, every
 * backend that is not a client (autovacuum, walsender, workers), the
 * sessions of the realtime server and of the backup / replication roles
 * (config studio.connections.protected_*) and, unless
 * studio.connections.allow_superuser_kill, the sessions of a superuser.
 *
 * Reading is probed like the database status: without the privilege to see
 * the other sessions the block reports `available: false` and a reason.
 */
class ConnectionsController extends Controller
{
    private const STATES = ['all', 'active', 'idle_in_transaction', 'blocked'];

    private const REFUSALS = [
        'own_backend', 'non_client_backend', 'protected_application', 'protected_role', 'superuser',
        'not_found', 'gone', 'insufficient_privilege', 'timeout',
    ];

    private const COLUMNS = <<<'SQL'
        a.pid, a.usename, a.application_name, host(a.client_addr) as client_addr, a.state,
        a.wait_event_type, a.wait_event, a.backend_type,
        to_char(a.query_start at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') as query_start,
        extract(epoch from now() - a.query_start) as query_seconds,
        extract(epoch from now() - a.state_change) as state_seconds,
        extract(epoch from now() - a.xact_start) as xact_seconds,
        left(a.query, 2000) as query,
        array_to_string(pg_blocking_pids(a.pid), ',') as blocked_by,
        s.ssl, s.version as ssl_version,
        (a.pid = pg_backend_pid()) as is_self,
        coalesce(r.rolsuper, false) as is_superuser
        SQL;

    private const FROM = <<<'SQL'
        from pg_stat_activity a
        left join pg_stat_ssl s on s.pid = a.pid
        left join pg_roles r on r.oid = a.usesysid
        SQL;

    public function __construct(private readonly DatabaseProbe $probe) {}

    public function index(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'state' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', self::STATES)],
            'application' => ['sometimes', 'nullable', 'string', 'max:128'],
        ]);
        $state = (string) ($filters['state'] ?? 'all');
        $application = (string) ($filters['application'] ?? '');

        $empty = [
            'available' => false,
            'reason' => null,
            'checked_at' => now()->toIso8601String(),
            'summary' => null,
            'applications' => [],
            'items' => [],
        ];

        try {
            $allowed = $this->probe->rows(<<<'SQL'
                select (select rolsuper from pg_roles where rolname = current_user)
                       or pg_has_role(current_user, 'pg_read_all_stats', 'member') as allowed
                SQL, [], $this->timeout())[0] ?? null;

            if ($allowed === null || ! (bool) $allowed->allowed) {
                return new JsonResponse(['data' => ['reason' => 'insufficient_privilege'] + $empty]);
            }

            $summary = $this->summary();
            $items = $this->sessions($state, $application);
            $applications = $this->applications();
        } catch (Throwable $e) {
            return new JsonResponse(['data' => ['reason' => $this->probe->reason($e)] + $empty]);
        }

        return new JsonResponse(['data' => [
            'available' => true,
            'reason' => null,
            'checked_at' => $empty['checked_at'],
            'summary' => $summary,
            'applications' => $applications,
            'items' => $items,
            'meta' => [
                'allow_superuser_kill' => (bool) config('studio.connections.allow_superuser_kill'),
                'max_rows' => (int) config('studio.connections.max_rows', 500),
            ],
        ]]);
    }

    public function cancel(Request $request, int $pid): JsonResponse
    {
        return $this->signal($request, $pid, 'cancel');
    }

    public function terminate(Request $request, int $pid): JsonResponse
    {
        return $this->signal($request, $pid, 'terminate');
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(): array
    {
        $row = $this->probe->rows(<<<'SQL'
            select count(*) filter (where backend_type = 'client backend') as total,
                   count(*) filter (where backend_type = 'client backend' and state = 'active') as active,
                   count(*) filter (where backend_type = 'client backend' and state = 'idle') as idle,
                   count(*) filter (where backend_type = 'client backend' and state like 'idle in transaction%') as idle_in_transaction,
                   count(*) filter (where backend_type = 'client backend' and state = 'active'
                                    and (cardinality(pg_blocking_pids(pid)) > 0
                                         or (wait_event_type is not null and wait_event_type not in ('Activity', 'Client')))) as waiting,
                   max(extract(epoch from now() - xact_start)) filter (where backend_type = 'client backend' and pid <> pg_backend_pid()) as longest_transaction,
                   current_setting('max_connections')::int as max_connections
            from pg_stat_activity
            SQL, [], $this->timeout())[0];

        $max = (int) $row->max_connections;
        $total = (int) $row->total;

        return [
            'total' => $total,
            'active' => (int) $row->active,
            'idle' => (int) $row->idle,
            'idle_in_transaction' => (int) $row->idle_in_transaction,
            'waiting' => (int) $row->waiting,
            'max_connections' => $max,
            'usage_percent' => $max > 0 ? round($total * 100 / $max, 1) : null,
            'longest_transaction_seconds' => $row->longest_transaction === null ? null : max(0.0, round((float) $row->longest_transaction, 1)),
        ];
    }

    /**
     * @return list<string>
     */
    private function applications(): array
    {
        $rows = $this->probe->rows(
            "select distinct a.application_name as name from pg_stat_activity a where a.datname = current_database() and a.application_name <> '' order by 1 limit 100",
            [],
            $this->timeout(),
        );

        return array_map(static fn (object $row): string => (string) DatabaseProbe::clean($row->name), $rows);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function sessions(string $state, string $application): array
    {
        $where = ['a.datname = current_database()'];
        $bindings = [];

        if ($state === 'active') {
            $where[] = "a.state = 'active'";
        } elseif ($state === 'idle_in_transaction') {
            $where[] = "a.state like 'idle in transaction%'";
        } elseif ($state === 'blocked') {
            $where[] = 'cardinality(pg_blocking_pids(a.pid)) > 0';
        }
        if ($application !== '') {
            $where[] = 'a.application_name = ?';
            $bindings[] = $application;
        }

        $sql = 'select '.self::COLUMNS.' '.self::FROM.' where '.implode(' and ', $where)
            .' order by extract(epoch from now() - a.query_start) desc nulls last, a.pid limit '.max(1, (int) config('studio.connections.max_rows', 500));

        return array_map($this->present(...), $this->probe->rows($sql, $bindings, $this->timeout()));
    }

    /**
     * @return array<string, mixed>
     */
    private function present(object $row): array
    {
        $blockedBy = $row->blocked_by === null || $row->blocked_by === ''
            ? []
            : array_map('intval', explode(',', (string) $row->blocked_by));
        $refusal = $this->refusal($row);

        return [
            'pid' => (int) $row->pid,
            'user' => DatabaseProbe::clean($row->usename),
            'application_name' => DatabaseProbe::clean($row->application_name),
            'client_addr' => $row->client_addr,
            'state' => $row->state,
            'wait_event_type' => $row->wait_event_type,
            'wait_event' => $row->wait_event,
            'backend_type' => $row->backend_type,
            'query_start' => $row->query_start,
            'query_seconds' => $this->seconds($row->query_seconds),
            'state_seconds' => $this->seconds($row->state_seconds),
            'xact_seconds' => $this->seconds($row->xact_seconds),
            'query' => DatabaseProbe::redact(DatabaseProbe::clean($row->query)),
            'blocked' => $blockedBy !== [],
            'blocked_by' => $blockedBy,
            'ssl' => $row->ssl === null ? null : (bool) $row->ssl,
            'ssl_version' => $row->ssl_version,
            'is_self' => (bool) $row->is_self,
            'is_superuser' => (bool) $row->is_superuser,
            'protected_reason' => $refusal,
        ];
    }

    /**
     * Why a session may not be cancelled or terminated from here, or null.
     */
    private function refusal(object $row): ?string
    {
        $application = (string) $row->application_name;
        $user = (string) $row->usename;

        return match (true) {
            (bool) $row->is_self => 'own_backend',
            $row->backend_type !== 'client backend' => 'non_client_backend',
            $this->matches((string) config('studio.connections.protected_applications', ''), $application) => 'protected_application',
            $this->matches((string) config('studio.connections.protected_roles', ''), $user) => 'protected_role',
            (bool) $row->is_superuser && ! config('studio.connections.allow_superuser_kill') => 'superuser',
            default => null,
        };
    }

    private function matches(string $pattern, string $subject): bool
    {
        if ($pattern === '') {
            return false;
        }

        // An invalid pattern (false) protects the session rather than exposing it.
        return @preg_match($pattern, $subject) !== 0;
    }

    private function signal(Request $request, int $pid, string $action): JsonResponse
    {
        // A PostgreSQL pid is an int4: anything larger names no session.
        if ($pid > 2147483647) {
            return $this->refused('not_found', 404);
        }

        try {
            $row = $this->probe->rows(
                'select '.self::COLUMNS.' '.self::FROM.' where a.pid = ? and (a.datname = current_database() or a.datname is null)',
                [$pid],
                $this->timeout(),
            )[0] ?? null;
        } catch (Throwable $e) {
            return $this->refused('error', 422);
        }

        if ($row === null) {
            return $this->refused('not_found', 404);
        }
        if (($reason = $this->refusal($row)) !== null) {
            return $this->refused($reason, 422);
        }

        // The checks are made again by the statement itself: a pid that was
        // given to another session since the read is left alone.
        $function = $action === 'cancel' ? 'pg_cancel_backend' : 'pg_terminate_backend';

        try {
            $done = $this->probe->rows(
                "select {$function}(a.pid) as done from pg_stat_activity a
                 where a.pid = ? and a.usename = ? and a.application_name = ?
                   and a.pid <> pg_backend_pid() and a.backend_type = 'client backend'",
                [$pid, (string) $row->usename, (string) $row->application_name],
                $this->timeout(),
            )[0] ?? null;
        } catch (Throwable $e) {
            $code = $this->probe->reason($e);

            return $this->refused($code, $code === 'insufficient_privilege' ? 403 : 422);
        }

        if ($done === null || ! (bool) $done->done) {
            return $this->refused('gone', 409);
        }

        activity('studio')
            ->causedBy($request->user())
            ->event($action === 'cancel' ? 'connection.cancelled' : 'connection.terminated')
            ->withProperties([
                'pid' => (int) $row->pid,
                'user' => DatabaseProbe::clean($row->usename),
                'application' => DatabaseProbe::clean($row->application_name),
                'query' => Str::limit((string) DatabaseProbe::redact(DatabaseProbe::clean((string) $row->query)), 200, ''),
                'ip' => $request->ip(),
            ])
            ->log('studio connections');

        return new JsonResponse(['data' => ['pid' => (int) $row->pid, 'action' => $action, 'signalled' => true]]);
    }

    private function refused(string $reason, int $status): JsonResponse
    {
        return new JsonResponse([
            'message' => __('studio.connection_'.(in_array($reason, self::REFUSALS, true) ? $reason : 'error')),
            'reason' => $reason,
        ], $status);
    }

    private function seconds(mixed $value): ?float
    {
        return $value === null ? null : max(0.0, round((float) $value, 3));
    }

    private function timeout(): int
    {
        return (int) config('studio.connections.timeout_ms', 3000);
    }
}
