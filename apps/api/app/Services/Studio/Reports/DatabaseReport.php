<?php

declare(strict_types=1);

namespace App\Services\Studio\Reports;

use App\Services\Studio\DatabaseProbe;
use Throwable;

/**
 * The health figures of the database for Studio > Reports and /api/metrics:
 * size, tables, connections, cache hit ratio and the counters of
 * pg_stat_database, and the slowest statements when pg_stat_statements is
 * there. Each block is probed on its own and reports itself unavailable
 * (with a short reason) instead of failing the page.
 */
class DatabaseReport
{
    public const TABLES = 15;

    public const STATEMENTS = 10;

    public function __construct(private readonly DatabaseProbe $probe) {}

    /**
     * @return array<string, mixed>
     */
    public function report(): array
    {
        return [
            'overview' => $this->overview(),
            'tables' => $this->tables(),
            'statements' => $this->statements(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function overview(): array
    {
        try {
            $row = $this->probe->rows(<<<'SQL'
                select pg_database_size(d.datname) as size_bytes,
                       (select count(*) from pg_stat_activity where backend_type = 'client backend') as connections,
                       current_setting('max_connections')::int as max_connections,
                       d.xact_commit, d.xact_rollback, d.blks_hit, d.blks_read, d.deadlocks, d.temp_bytes, d.temp_files,
                       to_char(d.stats_reset at time zone 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') as stats_reset
                from pg_stat_database d
                where d.datname = current_database()
                SQL, [], $this->timeout())[0] ?? null;
        } catch (Throwable $e) {
            return ['available' => false, 'reason' => $this->probe->reason($e)];
        }

        if ($row === null) {
            return ['available' => false, 'reason' => 'unsupported'];
        }

        $hit = (int) $row->blks_hit;
        $read = (int) $row->blks_read;
        $max = (int) $row->max_connections;
        $connections = (int) $row->connections;

        return [
            'available' => true,
            'reason' => null,
            'size_bytes' => (int) $row->size_bytes,
            'connections' => $connections,
            'max_connections' => $max,
            'connections_percent' => $max > 0 ? round($connections * 100 / $max, 1) : null,
            'cache_hit_ratio' => $hit + $read > 0 ? round($hit / ($hit + $read), 4) : null,
            'transactions_committed' => (int) $row->xact_commit,
            'transactions_rolled_back' => (int) $row->xact_rollback,
            'deadlocks' => (int) $row->deadlocks,
            'temp_bytes' => (int) $row->temp_bytes,
            'temp_files' => (int) $row->temp_files,
            'stats_reset' => $row->stats_reset,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function tables(): array
    {
        try {
            $rows = $this->probe->rows(<<<'SQL'
                select s.schemaname, s.relname,
                       pg_total_relation_size(s.relid) as total_bytes,
                       pg_relation_size(s.relid) as table_bytes,
                       pg_indexes_size(s.relid) as index_bytes,
                       coalesce(pg_total_relation_size(c.reltoastrelid), 0) as toast_bytes,
                       greatest(s.n_live_tup, 0) as row_estimate
                from pg_stat_user_tables s
                join pg_class c on c.oid = s.relid
                order by pg_total_relation_size(s.relid) desc, s.relname
                limit 15
                SQL, [], $this->timeout());
        } catch (Throwable $e) {
            return ['available' => false, 'reason' => $this->probe->reason($e), 'items' => []];
        }

        return [
            'available' => true,
            'reason' => null,
            'items' => array_map(static fn (object $row): array => [
                'schema' => DatabaseProbe::clean($row->schemaname),
                'table' => DatabaseProbe::clean($row->relname),
                'total_bytes' => (int) $row->total_bytes,
                'table_bytes' => (int) $row->table_bytes,
                'index_bytes' => (int) $row->index_bytes,
                'toast_bytes' => (int) $row->toast_bytes,
                'row_estimate' => (int) $row->row_estimate,
            ], $rows),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function statements(): array
    {
        $hint = 'Add pg_stat_statements to shared_preload_libraries, restart PostgreSQL, then run: create extension pg_stat_statements;';

        try {
            $installed = $this->probe->rows("select 1 as found from pg_extension where extname = 'pg_stat_statements'", [], $this->timeout()) !== [];
            if (! $installed) {
                return ['available' => false, 'reason' => 'extension_missing', 'hint' => $hint, 'items' => []];
            }

            $rows = $this->probe->rows(<<<'SQL'
                select s.queryid::text as queryid, s.calls, s.mean_exec_time, s.total_exec_time, left(s.query, 300) as query
                from pg_stat_statements s
                where s.dbid = (select oid from pg_database where datname = current_database())
                  and s.query not ilike '%pg_stat_statements%'
                order by s.mean_exec_time desc
                limit 10
                SQL, [], $this->timeout());
        } catch (Throwable $e) {
            $reason = $this->probe->reason($e);

            return ['available' => false, 'reason' => $reason, 'hint' => in_array($reason, ['not_loaded', 'unsupported'], true) ? $hint : null, 'items' => []];
        }

        return [
            'available' => true,
            'reason' => null,
            'hint' => null,
            'items' => array_map(static fn (object $row): array => [
                'queryid' => $row->queryid,
                'calls' => (int) $row->calls,
                'mean_ms' => round((float) $row->mean_exec_time, 2),
                'total_ms' => round((float) $row->total_exec_time, 1),
                'query' => trim((string) preg_replace('/\s+/', ' ', (string) DatabaseProbe::redact(DatabaseProbe::clean((string) $row->query)))),
            ], $rows),
        ];
    }

    private function timeout(): int
    {
        return (int) config('studio.reports.timeout_ms', 5000);
    }
}
