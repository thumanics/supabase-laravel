<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;

/**
 * Policies granted to `anon` / `public` whose USING clause is just `true`,
 * on a table that looks sensitive (config studio.advisor.sensitive_tables):
 * the policy opens every row to anyone.
 */
final class OpenPolicyRule extends BaseRule
{
    public function id(): string
    {
        return 'open_policy';
    }

    public function category(): string
    {
        return self::SECURITY;
    }

    public function run(): array
    {
        [$pattern, $insensitive] = $this->posix((string) $this->setting('sensitive_tables', '/^$/'));
        $operator = $insensitive ? '~*' : '~';

        $rows = $this->rows(<<<SQL
            select n.nspname as schema, c.relname as "table", p.polname as policy,
                   case p.polcmd when 'r' then 'select' when 'a' then 'insert' when 'w' then 'update' when 'd' then 'delete' else 'all' end as command,
                   (p.polroles = '{0}'::oid[]) as is_public
            from pg_policy p
            join pg_class c on c.oid = p.polrelid
            join pg_namespace n on n.oid = c.relnamespace
            where n.nspname = 'public'
              and (p.polroles = '{0}'::oid[]
                   or exists (select 1 from pg_roles r where r.oid = any(p.polroles) and r.rolname = 'anon'))
              and lower(btrim(coalesce(pg_get_expr(p.polqual, p.polrelid), ''))) in ('true', '(true)')
              and c.relname $operator ?
            order by c.relname, p.polname
            SQL, [$pattern]);

        return array_map(fn (object $row): Finding => new Finding(
            Finding::CRITICAL,
            $row->schema.'.'.$row->table.'#'.$row->policy,
            ['schema' => $row->schema, 'table' => $row->table, 'policy' => $row->policy, 'command' => $row->command, 'to' => $row->is_public ? 'public' : 'anon'],
            'drop policy '.$this->quote($row->policy).' on '.$this->qualified($row->schema, $row->table).';',
        ), $rows);
    }
}
