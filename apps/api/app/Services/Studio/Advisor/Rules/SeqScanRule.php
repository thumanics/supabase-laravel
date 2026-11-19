<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;

/**
 * Big tables that are read mostly by sequential scans: a filter column
 * probably lacks an index. Thresholds: config studio.advisor.seq_scan_*.
 */
final class SeqScanRule extends BaseRule
{
    public function id(): string
    {
        return 'seq_scan_heavy';
    }

    public function category(): string
    {
        return self::PERFORMANCE;
    }

    public function run(): array
    {
        $rows = $this->rows(<<<'SQL'
            select schemaname as schema, relname as "table", seq_scan, coalesce(idx_scan, 0) as idx_scan, n_live_tup,
                   seq_scan::float8 / nullif(seq_scan + coalesce(idx_scan, 0), 0) as ratio
            from pg_stat_user_tables
            where n_live_tup >= ?
              and seq_scan >= ?
              and seq_scan::float8 / nullif(seq_scan + coalesce(idx_scan, 0), 0) >= ?
            order by seq_scan desc
            limit 100
            SQL, [
            (int) $this->setting('seq_scan_min_rows', 10000),
            (int) $this->setting('seq_scan_min_scans', 100),
            (float) $this->setting('seq_scan_ratio', 0.5),
        ]);

        return array_map(function (object $row): Finding {
            $table = $this->qualified($row->schema, $row->table);

            return new Finding(
                Finding::WARNING,
                $row->schema.'.'.$row->table,
                [
                    'schema' => $row->schema,
                    'table' => $row->table,
                    'rows' => (int) $row->n_live_tup,
                    'seq_scan' => (int) $row->seq_scan,
                    'idx_scan' => (int) $row->idx_scan,
                    'percent' => (int) round(((float) $row->ratio) * 100),
                ],
                "-- Find the columns the slow queries filter or join on, then index them:\ncreate index concurrently if not exists on {$table} (/* column */);",
            );
        }, $rows);
    }
}
