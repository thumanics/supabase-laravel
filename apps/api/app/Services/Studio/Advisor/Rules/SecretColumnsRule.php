<?php

declare(strict_types=1);

namespace App\Services\Studio\Advisor\Rules;

use App\Services\Studio\Advisor\Finding;

/**
 * Columns whose name looks like a secret (config studio.sql.masked_columns:
 * password, token, secret...) that the roles `anon` / `authenticated` may
 * read through a grant. Critical when the table has no row level security.
 */
final class SecretColumnsRule extends BaseRule
{
    public function id(): string
    {
        return 'secret_columns';
    }

    public function category(): string
    {
        return self::SECURITY;
    }

    public function run(): array
    {
        [$pattern, $insensitive] = $this->posix((string) config('studio.sql.masked_columns', '/^$/'));
        $operator = $insensitive ? '~*' : '~';

        // Every readable column of a table that has a secret one is listed,
        // so that the fix can grant back the columns that are not secret.
        $rows = $this->rows(<<<SQL
            select n.nspname as schema, c.relname as "table", a.attname as "column", r.rolname as role,
                   c.relrowsecurity as rls, (a.attname $operator ?) as secret
            from pg_class c
            join pg_namespace n on n.oid = c.relnamespace
            join pg_attribute a on a.attrelid = c.oid and a.attnum > 0 and not a.attisdropped
            join pg_roles r on r.rolname in ('anon', 'authenticated')
            where n.nspname = 'public'
              and c.relkind in ('r', 'p', 'v', 'm')
              and has_column_privilege(r.rolname, c.oid, a.attnum, 'SELECT')
              and c.oid in (
                  select a2.attrelid from pg_attribute a2
                  where a2.attnum > 0 and not a2.attisdropped and a2.attname $operator ?
              )
            order by c.relname, a.attnum, r.rolname
            SQL, [$pattern, $pattern]);

        /** @var array<string, array{schema: string, table: string, rls: bool, secrets: array<string, true>, safe: array<string, true>, roles: array<string, true>}> $tables */
        $tables = [];
        foreach ($rows as $row) {
            $key = $row->schema.'.'.$row->table;
            $tables[$key] ??= ['schema' => $row->schema, 'table' => $row->table, 'rls' => (bool) $row->rls, 'secrets' => [], 'safe' => [], 'roles' => []];
            if ((bool) $row->secret) {
                $tables[$key]['secrets'][$row->column] = true;
                $tables[$key]['roles'][$row->role] = true;
            } else {
                $tables[$key]['safe'][$row->column] = true;
            }
        }

        // Laravel's own tables (config rls.grants.internal: sessions,
        // password_reset_tokens, cache...) are granted on purpose, because
        // Laravel reads and writes them under the request's role; revoking the
        // grant would break the sign-in or the password reset. They are not
        // reachable by a client as long as the REST API does not expose them.
        $internal = array_filter((array) config('rls.grants.internal', []), 'is_string');

        $findings = [];
        foreach ($tables as $key => $info) {
            if ($info['secrets'] === []) {
                continue;
            }
            if ($info['schema'] === 'public' && in_array($info['table'], $internal, true) && ! $this->isExposed($info['schema'], $info['table'])) {
                continue;
            }

            $roleList = implode(', ', array_keys($info['roles']));
            $target = $this->qualified($info['schema'], $info['table']);
            $fix = "revoke select on table {$target} from {$roleList};";
            if ($info['safe'] !== []) {
                $safe = implode(', ', array_map($this->quote(...), array_keys($info['safe'])));
                $fix .= "\ngrant select ({$safe}) on table {$target} to {$roleList};";
            }

            $findings[] = new Finding(
                $info['rls'] ? Finding::WARNING : Finding::CRITICAL,
                $key,
                ['schema' => $info['schema'], 'table' => $info['table'], 'columns' => implode(', ', array_keys($info['secrets'])), 'roles' => $roleList, 'rls' => $info['rls']],
                $fix,
            );
        }

        return $findings;
    }
}
