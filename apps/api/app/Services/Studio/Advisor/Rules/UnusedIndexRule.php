<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;

/**
 * Indexes never used since the statistics were reset (idx_scan = 0) and
 * bigger than config studio.advisor.unused_index_min_bytes; the ones that
 * back a primary key, a unique or an exclusion constraint are left out.
 */
final class UnusedIndexRule extends BaseRule
{
    public function id(): string
    {
        return 'unused_index';
    }

    public function category(): string
    {
        return self::PERFORMANCE;
    }

    public function run(): array
    {
        $rows = $this->rows(<<<'SQL'
            select s.schemaname as schema, s.relname as "table", s.indexrelname as index,
                   pg_relation_size(s.indexrelid) as bytes
            from pg_stat_user_indexes s
            join pg_index i on i.indexrelid = s.indexrelid
            where s.idx_scan = 0
              and not i.indisprimary
              and not i.indisunique
              and not i.indisexclusion
              and not exists (select 1 from pg_constraint c where c.conindid = s.indexrelid)
              and pg_relation_size(s.indexrelid) > ?
            order by pg_relation_size(s.indexrelid) desc, s.indexrelname
            limit 200
            SQL, [(int) $this->setting('unused_index_min_bytes', 1048576)]);

        return array_map(fn (object $row): Finding => new Finding(
            Finding::INFO,
            $row->schema.'.'.$row->index,
            ['schema' => $row->schema, 'table' => $row->table, 'index' => $row->index, 'bytes' => (int) $row->bytes],
            'drop index concurrently if exists '.$this->qualified($row->schema, $row->index).';',
        ), $rows);
    }
}
