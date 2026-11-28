<?php

namespace SupabaseLaravel\Rls\Eloquent;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\PostgresConnection;
use SupabaseLaravel\Rls\RlsManager;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * The columns of a table listed in `rls.grants.secret_columns` that the role
 * of the current RLS context (anon, authenticated) may read: the grant sync
 * gives these roles SELECT on every column but the secret ones, so a
 * `select *` of theirs is refused (42501, permission denied). The query of a
 * model built on PermittedColumnsQuery names these columns instead of `*`.
 *
 * Read from the catalog (has_column_privilege, as the role in place), so a
 * column added later and not granted yet is left out rather than failing the
 * query. Kept for the request (a scoped instance), per connection, role and
 * table. Nothing is looked up outside an RLS context, under the service role
 * (BYPASSRLS, ALL on every table) or when the role reads every column.
 */
class PermittedColumns
{
    /** @var array<string, list<string>|null> */
    private array $known = [];

    public function __construct(
        private readonly RlsManager $rls,
        private readonly Repository $config,
    ) {}

    /**
     * The readable columns, in table order, or null to keep `*`.
     *
     * @return list<string>|null
     */
    public function of(ConnectionInterface $connection, string $table): ?array
    {
        $role = $this->rls->role();

        if ($role === null || $role === $this->rls->roleName('service') || ! $connection instanceof PostgresConnection) {
            return null;
        }

        if (! array_key_exists($table, (array) $this->config->get('rls.grants.secret_columns', []))) {
            return null;
        }

        $key = $connection->getName().'|'.$role.'|'.$table;

        if (array_key_exists($key, $this->known)) {
            return $this->known[$key];
        }

        $rows = $connection->select(<<<'SQL'
            select a.attname as name, pg_catalog.has_column_privilege(a.attrelid, a.attnum, 'SELECT') as readable
            from pg_catalog.pg_attribute a
            where a.attrelid = pg_catalog.to_regclass(?) and a.attnum > 0 and not a.attisdropped
            order by a.attnum
            SQL, [Sql::identifier($connection->getTablePrefix().$table)]);

        $readable = [];

        foreach ($rows as $row) {
            if ((bool) $row->readable) {
                $readable[] = (string) $row->name;
            }
        }

        return $this->known[$key] = $readable === [] || count($readable) === count($rows) ? null : $readable;
    }
}
