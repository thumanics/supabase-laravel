<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;

/**
 * Tables with many dead tuples, or that no vacuum and no analyze ever
 * touched. Thresholds: config studio.advisor.dead_tuples_*,
 * never_vacuumed_min_rows.
 */
final class DeadTuplesRule extends BaseRule
{
    public function id(): string
    {
        return 'dead_tuples';
    }

    public function category(): string
    {
        return self::PERFORMANCE;
    }

    public function run(): array
    {
        $rows = $this->rows(<<<'SQL'
            select schemaname as schema, relname as "table", n_live_tup, n_dead_tup,
                   n_dead_tup::float8 / nullif(n_live_tup + n_dead_tup, 0) as ratio,
                   (last_vacuum is null and last_autovacuum is null and last_analyze is null and last_autoanalyze is null) as never
            from pg_stat_user_tables
            where (n_dead_tup >= ? and n_dead_tup::float8 / nullif(n_live_tup + n_dead_tup, 0) >= ?)
               or (last_vacuum is null and last_autovacuum is null and last_analyze is null and last_autoanalyze is null
                   and n_live_tup + n_dead_tup >= ?)
            order by n_dead_tup desc, relname
            limit 200
            SQL, [
            (int) $this->setting('dead_tuples_min', 1000),
            (float) $this->setting('dead_tuples_ratio', 0.1),
            (int) $this->setting('never_vacuumed_min_rows', 1000),
        ]);

        return array_map(function (object $row): Finding {
            $dead = (int) $row->n_dead_tup >= (int) $this->setting('dead_tuples_min', 1000)
                && (float) $row->ratio >= (float) $this->setting('dead_tuples_ratio', 0.1);

            return new Finding(
                $dead ? Finding::WARNING : Finding::INFO,
                $row->schema.'.'.$row->table,
                [
                    'schema' => $row->schema,
                    'table' => $row->table,
                    'kind' => $dead ? 'dead' : 'never',
                    'live' => (int) $row->n_live_tup,
                    'dead' => (int) $row->n_dead_tup,
                    'percent' => (int) round(((float) $row->ratio) * 100),
                ],
                'vacuum (analyze) '.$this->qualified($row->schema, $row->table).';',
            );
        }, $rows);
    }
}
