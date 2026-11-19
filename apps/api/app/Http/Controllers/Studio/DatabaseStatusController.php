<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Services\Studio\DatabaseBackups;
use App\Services\Studio\DatabaseProbe;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use PDO;
use Throwable;

/**
 * Studio > Database: state of the WAL archiving (restore to a point in
 * time) and of the read replica, as SQL tells it.
 *
 * - GET /api/studio/database/status
 *
 * Read only. pgBackRest lives in the database container
 * (production/postgres-ha): the API cannot run it. What is shown is what
 * PostgreSQL knows (its settings, pg_stat_archiver, pg_stat_replication
 * and, when DB_READ_HOST names a replica, what that server answers) and
 * what the backup companion of that stack wrote in its tables: the backups
 * it sees, a summary of the remote storages and the restores asked from here
 * (`backups`, `remotes`, `restore_requests`; see DatabaseBackups and
 * DatabaseBackupController for the writes).
 *
 * Every block is probed on its own, in a short transaction with a statement
 * timeout: a missing privilege, a missing view or a replica that does not
 * answer gives `available: false` and a reason for that block, never an
 * error for the page. Neither the archive command nor a password is ever
 * part of the answer.
 */
class DatabaseStatusController extends Controller
{
    /** Statement timeout of a probe, and connect timeout of the replica. */
    protected const TIMEOUT_MS = 3000;

    private const READ_CONNECTION = 'pgsql_read';

    private const PROBE_CONNECTION = 'studio_database_probe';

    private const RESTORE_SCRIPT = 'apps/api/production/postgres-ha/scripts/restore-pitr.sh';

    public function __invoke(DatabaseBackups $backups): JsonResponse
    {
        $archiving = $this->archiving();

        return new JsonResponse([
            'data' => [
                'checked_at' => now()->toIso8601String(),
                'primary' => $this->primary(),
                'archiving' => $archiving,
                'replicas' => $this->replicas(),
                'read_connection' => $this->readConnection(),
                'restore' => $this->restore($archiving['restorable_until'] ?? null),
                'network' => $this->network(),
                'backups' => $backups->backups(),
                'remotes' => $backups->remotesSummary(),
                'restore_requests' => $backups->restoreRequests(),
            ],
        ]);
    }

    /**
     * Rows of one probe. Overridable: the tests make a probe fail here.
     *
     * @return list<object>
     */
    protected function rows(?string $connection, string $sql): array
    {
        $database = DB::connection($connection);

        return $database->transaction(static function () use ($database, $sql): array {
            $database->statement('set local statement_timeout = '.self::TIMEOUT_MS);

            return array_values($database->select($sql));
        });
    }

    /**
     * @return array<string, mixed>
     */
    private function primary(): array
    {
        $empty = [
            'version' => null,
            'in_recovery' => null,
            'wal_level' => null,
            'archive_mode' => null,
            'archive_command_set' => null,
            'archive_timeout' => null,
            'current_lsn' => null,
            'database_size' => null,
        ];

        try {
            $row = $this->rows(null, <<<'SQL'
                select current_setting('server_version') as version,
                       pg_is_in_recovery() as in_recovery,
                       current_setting('wal_level') as wal_level,
                       current_setting('archive_mode') as archive_mode,
                       (select setting::int from pg_settings where name = 'archive_timeout') as archive_timeout,
                       (case when pg_is_in_recovery() then pg_last_wal_replay_lsn() else pg_current_wal_lsn() end)::text as current_lsn,
                       pg_database_size(current_database()) as database_size
                SQL)[0] ?? null;
        } catch (Throwable $e) {
            return ['available' => false, 'reason' => $this->reason($e)] + $empty;
        }

        if ($row === null) {
            return ['available' => false, 'reason' => 'error'] + $empty;
        }

        return [
            'available' => true,
            'reason' => null,
            'version' => (string) $row->version,
            'in_recovery' => (bool) $row->in_recovery,
            'wal_level' => (string) $row->wal_level,
            'archive_mode' => (string) $row->archive_mode,
            'archive_command_set' => $this->archiveCommandSet(),
            'archive_timeout' => $row->archive_timeout === null ? null : (int) $row->archive_timeout,
            'current_lsn' => $row->current_lsn,
            'database_size' => $row->database_size === null ? null : (int) $row->database_size,
        ];
    }

    /**
     * Whether an archive command is set: the comparison is made by
     * PostgreSQL, the text of the command never leaves it. Null when the
     * role may not read the setting.
     */
    private function archiveCommandSet(): ?bool
    {
        try {
            $row = $this->rows(null, <<<'SQL'
                select current_setting('archive_command') not in ('', '(disabled)') as is_set
                SQL)[0] ?? null;
        } catch (Throwable) {
            return null;
        }

        return $row === null ? null : (bool) $row->is_set;
    }

    /**
     * @return array<string, mixed>
     */
    private function archiving(): array
    {
        $empty = [
            'enabled' => null,
            'archived_count' => null,
            'last_archived_wal' => null,
            'last_archived_time' => null,
            'failed_count' => null,
            'last_failed_wal' => null,
            'last_failed_time' => null,
            'healthy' => null,
            'restorable_until' => null,
            'restorable_age_seconds' => null,
        ];

        try {
            $row = $this->rows(null, <<<'SQL'
                select current_setting('archive_mode') in ('on', 'always') as enabled,
                       a.archived_count,
                       a.last_archived_wal,
                       to_char(a.last_archived_time at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') as last_archived_time,
                       a.failed_count,
                       a.last_failed_wal,
                       to_char(a.last_failed_time at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') as last_failed_time,
                       (a.last_failed_time is null
                           or (a.last_archived_time is not null and a.last_failed_time <= a.last_archived_time)) as no_recent_failure,
                       extract(epoch from now() - a.last_archived_time) as age
                from pg_stat_archiver a
                SQL)[0] ?? null;
        } catch (Throwable $e) {
            return ['available' => false, 'reason' => $this->reason($e)] + $empty;
        }

        if ($row === null) {
            return ['available' => false, 'reason' => 'error'] + $empty;
        }

        $enabled = (bool) $row->enabled;

        return [
            'available' => true,
            'reason' => null,
            'enabled' => $enabled,
            'archived_count' => (int) $row->archived_count,
            'last_archived_wal' => $row->last_archived_wal,
            'last_archived_time' => $row->last_archived_time,
            'failed_count' => (int) $row->failed_count,
            'last_failed_wal' => $row->last_failed_wal,
            'last_failed_time' => $row->last_failed_time,
            // Archiving on, and no failure more recent than the last success.
            'healthy' => $enabled && (bool) $row->no_recent_failure,
            // The latest instant a restore can certainly reach.
            'restorable_until' => $enabled ? $row->last_archived_time : null,
            'restorable_age_seconds' => $enabled && $row->age !== null ? max(0, (int) round((float) $row->age)) : null,
        ];
    }

    /**
     * @return array{available: bool, reason: string|null, items: list<array<string, mixed>>}
     */
    private function replicas(): array
    {
        try {
            // Without pg_read_all_stats (pg_monitor) the view answers, with
            // every column of the other sessions empty: said, not shown.
            $allowed = $this->rows(null, <<<'SQL'
                select (select rolsuper from pg_roles where rolname = current_user)
                       or pg_has_role(current_user, 'pg_read_all_stats', 'member') as allowed
                SQL)[0] ?? null;

            if ($allowed === null || ! (bool) $allowed->allowed) {
                return ['available' => false, 'reason' => 'insufficient_privilege', 'items' => []];
            }

            $rows = $this->rows(null, <<<'SQL'
                select application_name,
                       host(client_addr) as client_addr,
                       state,
                       sync_state,
                       sent_lsn::text as sent_lsn,
                       replay_lsn::text as replay_lsn,
                       (case when pg_is_in_recovery() then null
                             else pg_wal_lsn_diff(pg_current_wal_lsn(), replay_lsn) end)::bigint as lag_bytes,
                       extract(epoch from write_lag) as write_lag,
                       extract(epoch from flush_lag) as flush_lag,
                       extract(epoch from replay_lag) as replay_lag
                from pg_stat_replication
                order by application_name, client_addr
                SQL);
        } catch (Throwable $e) {
            return ['available' => false, 'reason' => $this->reason($e), 'items' => []];
        }

        return [
            'available' => true,
            'reason' => null,
            'items' => array_map(fn (object $row): array => [
                'application_name' => $row->application_name,
                'client_addr' => $row->client_addr,
                'state' => $row->state,
                'sync_state' => $row->sync_state,
                'sent_lsn' => $row->sent_lsn,
                'replay_lsn' => $row->replay_lsn,
                'lag_bytes' => $row->lag_bytes === null ? null : (int) $row->lag_bytes,
                'write_lag_seconds' => $this->seconds($row->write_lag),
                'flush_lag_seconds' => $this->seconds($row->flush_lag),
                'replay_lag_seconds' => $this->seconds($row->replay_lag),
            ], $rows),
        ];
    }

    /**
     * The read connection is "configured" when it names another server
     * than the default connection (without DB_READ_HOST it is the primary
     * under another name). It is then asked directly, on a throwaway copy
     * of the connection that gives up connecting after a few seconds.
     *
     * @return array<string, mixed>
     */
    private function readConnection(): array
    {
        /** @var array<string, mixed>|null $read */
        $read = config('database.connections.'.self::READ_CONNECTION);
        /** @var array<string, mixed> $primary */
        $primary = (array) config('database.connections.'.config('database.default'), []);

        $host = is_array($read) ? (string) ($read['host'] ?? '') : '';
        $port = is_array($read) ? (string) ($read['port'] ?? '') : '';
        $configured = is_array($read) && $host !== ''
            && ($host !== (string) ($primary['host'] ?? '') || $port !== (string) ($primary['port'] ?? ''));

        $state = [
            'configured' => $configured,
            'host' => $configured ? $host : null,
            'port' => $configured && $port !== '' ? (int) $port : null,
            'reachable' => null,
            'reason' => null,
            'in_recovery' => null,
            'replay_lag_seconds' => null,
            // Whether the Data API (/rest/v1 GETs, GraphQL queries) reads there.
            'data_api' => config('rest.read_connection') === self::READ_CONNECTION,
        ];

        if (! $configured) {
            return $state;
        }

        config(['database.connections.'.self::PROBE_CONNECTION => array_replace($read, [
            'options' => [PDO::ATTR_TIMEOUT => (int) ceil(self::TIMEOUT_MS / 1000)],
        ])]);

        try {
            $row = $this->rows(self::PROBE_CONNECTION, <<<'SQL'
                select pg_is_in_recovery() as in_recovery,
                       case when pg_last_wal_receive_lsn() = pg_last_wal_replay_lsn() then 0
                            else extract(epoch from now() - pg_last_xact_replay_timestamp()) end as replay_lag
                SQL)[0] ?? null;

            return array_replace($state, [
                'reachable' => true,
                'in_recovery' => $row === null ? null : (bool) $row->in_recovery,
                'replay_lag_seconds' => $row === null ? null : $this->seconds($row->replay_lag),
            ]);
        } catch (Throwable $e) {
            return array_replace($state, ['reachable' => false, 'reason' => $this->reason($e)]);
        } finally {
            DB::purge(self::PROBE_CONNECTION);
        }
    }

    /**
     * How to restore: a console operation (the database is stopped), never
     * the browser. The commands are those of the header of the script.
     *
     * @return array<string, mixed>
     */
    private function restore(?string $restorableUntil): array
    {
        $target = $restorableUntil !== null
            ? str_replace(['T', 'Z'], [' ', '+00'], $restorableUntil)
            : '2026-11-16 12:00:00+00';
        $command = 'docker compose run --rm --entrypoint restore-pitr.sh postgres "'.$target.'"';

        return [
            'script' => self::RESTORE_SCRIPT,
            'directory' => dirname(self::RESTORE_SCRIPT, 2),
            'target' => $target,
            'command' => $command,
            'steps' => [
                'docker compose stop postgres postgres-backup postgres-replica',
                $command,
                'docker compose up -d postgres postgres-backup',
            ],
        ];
    }

    /**
     * Network and TLS, read only: whether the server has ssl on, the TLS of
     * this very session, and the rules of pg_hba.conf when the role may read
     * them (superuser, or EXECUTE on pg_hba_file_rules()). Each part is probed
     * on its own; the texts of the catalogs are scrubbed.
     *
     * @return array<string, mixed>
     */
    private function network(): array
    {
        $server = ['available' => false, 'reason' => 'error', 'ssl' => null];
        $session = ['available' => false, 'reason' => 'error', 'ssl' => null, 'version' => null, 'cipher' => null, 'bits' => null];
        $hba = ['available' => false, 'reason' => 'error', 'items' => []];

        try {
            $row = $this->rows(null, "select current_setting('ssl') as ssl")[0] ?? null;
            $server = ['available' => $row !== null, 'reason' => null, 'ssl' => $row === null ? null : $row->ssl === 'on'];
        } catch (Throwable $e) {
            $server['reason'] = $this->reason($e);
        }

        try {
            $row = $this->rows(null, 'select ssl, version, cipher, bits from pg_stat_ssl where pid = pg_backend_pid()')[0] ?? null;
            $session = [
                'available' => true,
                'reason' => null,
                'ssl' => $row !== null && (bool) $row->ssl,
                'version' => $row === null ? null : DatabaseProbe::clean($row->version),
                'cipher' => $row === null ? null : DatabaseProbe::clean($row->cipher),
                'bits' => $row === null || $row->bits === null ? null : (int) $row->bits,
            ];
        } catch (Throwable $e) {
            $session['reason'] = $this->reason($e);
        }

        try {
            $rows = $this->rows(null, <<<'SQL'
                select line_number,
                       type,
                       array_to_string(database, ',') as database,
                       array_to_string(user_name, ',') as user_name,
                       address,
                       netmask,
                       auth_method
                from pg_hba_file_rules
                where error is null
                order by line_number
                limit 200
                SQL);
            $hba = [
                'available' => true,
                'reason' => null,
                'items' => array_map(static fn (object $row): array => [
                    'line' => (int) $row->line_number,
                    'type' => DatabaseProbe::clean($row->type),
                    'database' => DatabaseProbe::clean($row->database),
                    'user' => DatabaseProbe::clean($row->user_name),
                    'address' => DatabaseProbe::clean($row->address === null ? null : trim($row->address.' '.($row->netmask ?? ''))),
                    'method' => DatabaseProbe::clean($row->auth_method),
                ], $rows),
            ];
        } catch (Throwable $e) {
            $hba['reason'] = $this->reason($e);
        }

        return [
            'server' => $server,
            'session' => $session,
            'hba' => $hba,
            'how' => [
                'env' => ['POSTGRES_ALLOWED_CIDRS', 'POSTGRES_SSL'],
                'directory' => 'apps/api/production/postgres-ha',
            ],
        ];
    }

    private function seconds(mixed $value): ?float
    {
        return $value === null ? null : max(0.0, round((float) $value, 3));
    }

    /**
     * A short reason, never the message of the driver (it names servers).
     */
    private function reason(Throwable $e): string
    {
        $previous = $e->getPrevious() ?? $e;
        $state = (string) $previous->getCode();
        $message = $previous->getMessage();

        return match (true) {
            $state === '42501' => 'insufficient_privilege',
            $state === '57014' => 'timeout',
            $state === '42P01', $state === '42883', $state === '42704' => 'unsupported',
            $state === '7', str_starts_with($state, '08'), str_contains($message, 'SQLSTATE[08') => 'unreachable',
            default => 'error',
        };
    }
}
