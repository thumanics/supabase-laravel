<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;

/**
 * Row level security is on but no policy exists: nobody except the owner
 * (and the roles that bypass RLS) can read or write the table.
 */
final class RlsNoPolicyRule extends BaseRule
{
    public function id(): string
    {
        return 'rls_no_policy';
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
              and c.relrowsecurity
              and not exists (select 1 from pg_policy p where p.polrelid = c.oid)
            order by c.relname
            SQL);

        return array_map(function (object $row): Finding {
            $table = $this->qualified($row->schema, $row->table);

            return new Finding(
                $this->isExposed($row->schema, $row->table) ? Finding::WARNING : Finding::INFO,
                $row->schema.'.'.$row->table,
                ['schema' => $row->schema, 'table' => $row->table],
                'create policy '.$this->quote($row->table.'_select')." on {$table}\n  for select to authenticated\n  using ( /* condition on the row, e.g. user_id = auth.uid() */ );",
            );
        }, $rows);
    }
}
