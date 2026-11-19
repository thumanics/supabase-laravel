<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;

/**
 * Indexes of one table with the same columns, operator classes, expression
 * and predicate: each one costs writes and space, one is enough. The one
 * that backs a constraint is the one kept.
 */
final class DuplicateIndexRule extends BaseRule
{
    public function id(): string
    {
        return 'duplicate_index';
    }

    public function category(): string
    {
        return self::PERFORMANCE;
    }

    public function run(): array
    {
        $system = self::SYSTEM_SCHEMAS_SQL;

        $rows = $this->rows(<<<SQL
            select n.nspname as schema, t.relname as "table", ic.relname as index,
                   (i.indisprimary or i.indisunique or exists (select 1 from pg_constraint c where c.conindid = i.indexrelid)) as keeps,
                   concat_ws('|', i.indrelid::text, i.indkey::text, i.indclass::text, i.indcollation::text, i.indoption::text,
                             coalesce(pg_get_expr(i.indexprs, i.indrelid), ''), coalesce(pg_get_expr(i.indpred, i.indrelid), ''),
                             ic.relam::text) as signature
            from pg_index i
            join pg_class ic on ic.oid = i.indexrelid
            join pg_class t on t.oid = i.indrelid
            join pg_namespace n on n.oid = t.relnamespace
            where i.indisvalid and $system
            order by n.nspname, t.relname, i.indexrelid
            SQL);

        /** @var array<string, list<object>> $groups */
        $groups = [];
        foreach ($rows as $row) {
            $groups[$row->signature][] = $row;
        }

        $findings = [];
        foreach ($groups as $group) {
            if (count($group) < 2) {
                continue;
            }

            // Constraint backed indexes first: they stay.
            usort($group, static fn (object $a, object $b): int => (int) (bool) $b->keeps <=> (int) (bool) $a->keeps);
            $kept = $group[0];
            $drop = array_values(array_filter(array_slice($group, 1), static fn (object $row): bool => ! (bool) $row->keeps));
            if ($drop === []) {
                continue;
            }

            $names = array_map(static fn (object $row): string => $row->index, $drop);
            sort($names);
            $fix = implode("\n", array_map(fn (string $name): string => 'drop index concurrently if exists '.$this->qualified($kept->schema, $name).';', $names));

            $findings[] = new Finding(
                Finding::WARNING,
                $kept->schema.'.'.$kept->table.'#'.implode(',', $names),
                ['schema' => $kept->schema, 'table' => $kept->table, 'kept' => $kept->index, 'duplicates' => implode(', ', $names)],
                $fix,
            );
        }

        return $findings;
    }
}
