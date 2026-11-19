<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;
use App\Services\Studio\Advisor\RuleUnavailable;
use App\Services\Studio\DatabaseProbe;

/**
 * The slowest statements of pg_stat_statements, when the extension is
 * there. It is never created here: without it the rule is unavailable and
 * says how to enable it.
 */
final class SlowStatementsRule extends BaseRule
{
    public const HINT = 'Add pg_stat_statements to shared_preload_libraries, restart PostgreSQL, then run: create extension pg_stat_statements;';

    public function id(): string
    {
        return 'slow_statements';
    }

    public function category(): string
    {
        return self::PERFORMANCE;
    }

    public function run(): array
    {
        $installed = $this->rows("select 1 as found from pg_extension where extname = 'pg_stat_statements'") !== [];
        if (! $installed) {
            throw new RuleUnavailable('extension_missing', self::HINT);
        }

        try {
            $rows = $this->rows(<<<'SQL'
                select s.queryid::text as queryid, s.calls, s.mean_exec_time, s.total_exec_time, left(s.query, 300) as query
                from pg_stat_statements s
                where s.dbid = (select oid from pg_database where datname = current_database())
                  and s.calls >= ?
                  and s.mean_exec_time >= ?
                  and s.query not ilike '%pg_stat_statements%'
                order by s.mean_exec_time desc
                limit 10
                SQL, [(int) $this->setting('slow_statement_min_calls', 5), (float) $this->setting('slow_statement_ms', 100)]);
        } catch (\Throwable $e) {
            // Installed but not preloaded: reading the view fails (55000).
            if ($this->probe->reason($e) === 'not_loaded') {
                throw new RuleUnavailable('not_loaded', self::HINT);
            }

            throw $e;
        }

        return array_map(function (object $row): Finding {
            $mean = round((float) $row->mean_exec_time, 1);
            $query = trim((string) preg_replace('/\s+/', ' ', (string) DatabaseProbe::redact(DatabaseProbe::clean((string) $row->query))));

            return new Finding(
                $mean >= 1000 ? Finding::WARNING : Finding::INFO,
                'query:'.$row->queryid,
                ['queryid' => $row->queryid, 'calls' => (int) $row->calls, 'mean_ms' => $mean, 'total_ms' => round((float) $row->total_exec_time, 1), 'query' => $query],
                "-- Read the plan of a typical call, then index what it scans:\n-- explain (analyze, buffers) {$query}",
            );
        }, $rows);
    }
}
