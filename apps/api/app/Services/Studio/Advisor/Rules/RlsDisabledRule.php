<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;

/**
 * Tables of the `public` schema (and so those the Data API serves) that
 * have row level security switched off: whoever may read the table reads
 * every row. Critical when the Data API exposes the table.
 *
 * Laravel's own tables (config rls.grants.internal: sessions, cache, jobs,
 * settings, the permission tables...) are left out while the Data API does
 * not serve them: config/rls.php documents them as granted to anon and
 * authenticated WITHOUT row level security on purpose, because the
 * framework reads and writes them under the request's role (a policy-less
 * RLS would hide their rows from it). The same exception as
 * SecretColumnsRule; once exposed, such a table is reported, critical.
 */
final class RlsDisabledRule extends BaseRule
{
    public function id(): string
    {
        return 'rls_disabled';
    }

    public function category(): string
    {
        return self::SECURITY;
    }

    public function run(): array
    {
        $rows = $this->rows(<<<'SQL'
            select n.nspname as schema, c.relname as "table"
            from pg_class c
            join pg_namespace n on n.oid = c.relnamespace
            where n.nspname = 'public'
              and c.relkind in ('r', 'p')
              and not c.relispartition
              and not c.relrowsecurity
              and not exists (select 1 from pg_depend d where d.classid = 'pg_class'::regclass and d.objid = c.oid and d.deptype = 'e')
            order by c.relname
            SQL);

        $rows = array_values(array_filter($rows, fn (object $row): bool => ! $this->isInternal($row->schema, $row->table)));

        return array_map(function (object $row): Finding {
            $exposed = $this->isExposed($row->schema, $row->table);

            return new Finding(
                $exposed ? Finding::CRITICAL : Finding::WARNING,
                $row->schema.'.'.$row->table,
                ['schema' => $row->schema, 'table' => $row->table, 'exposed' => $exposed],
                'alter table '.$this->qualified($row->schema, $row->table).' enable row level security;',
            );
        }, $rows);
    }
}
