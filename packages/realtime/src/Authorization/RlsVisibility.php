<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Authorization;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\QueryException;
use stdClass;
use SupabaseLaravel\Realtime\Contracts\BatchVisibility;
use SupabaseLaravel\Realtime\Contracts\BulkVisibility;
use SupabaseLaravel\Realtime\Contracts\Visibility;
use SupabaseLaravel\Realtime\Support\Sql;
use SupabaseLaravel\Rls\RlsContext;
use SupabaseLaravel\Rls\RlsManager;

/**
 * Visibility decided by PostgreSQL through the rls package: a row is
 * visible to a user when `select 1 from <table> where <pk>` returns it
 * under `SET LOCAL ROLE authenticated` + that user's claims (Rls::asUser),
 * exactly what /rest/v1 would return them. A refused privilege (42501) or
 * any other database error counts as not visible: the check fails closed.
 *
 * This is what Supabase's WAL reader does for every subscriber
 * (https://github.com/supabase/walrus: `is_visible_through_filters` +
 * the row re-selected with the subscriber's claims), columns included:
 * the ones the role cannot SELECT are dropped from the payload.
 */
class RlsVisibility implements BatchVisibility, BulkVisibility, Visibility
{
    public function __construct(
        protected RlsManager $rls,
        protected Repository $config,
    ) {}

    /** @var array<string, array{0: float, 1: array<string, mixed>}> */
    protected array $claims = [];

    /**
     * SELECT on the table or on some of its columns: a table whose secret
     * columns are not granted (rls.grants.secret_columns) is still read,
     * without them (readableColumns()).
     */
    public function canReadTable(string $table): bool
    {
        $row = $this->rls->connection()->selectOne(
            'select pg_catalog.has_any_column_privilege(?, ?::regclass, ?) as allowed',
            [$this->rls->roleName('authenticated'), $this->qualified($table), 'SELECT'],
        );

        return $row !== null && (bool) $row->allowed;
    }

    public function canSeeRow(Authenticatable $user, string $table, array $key): bool
    {
        if ($key === []) {
            return false;
        }

        try {
            return (bool) $this->rls->as($this->rls->roleName('authenticated'), $this->claimsOf($user), function () use ($table, $key): bool {
                $query = $this->rls->connection()->table($table);

                foreach ($key as $column => $value) {
                    $query->where(Sql::name((string) $column), '=', $value);
                }

                return $query->select(new Expression('1'))->exists();
            });
        } catch (QueryException) {
            return false;
        }
    }

    public function visibleKeys(Authenticatable $user, string $table, string $column, array $values): ?array
    {
        if ($values === []) {
            return [];
        }

        try {
            return $this->rls->as($this->rls->roleName('authenticated'), $this->claimsOf($user), function () use ($table, $column, $values): array {
                $name = Sql::name($column);

                return array_values($this->rls->connection()->table($table)->whereIn($name, $values)->pluck($name)
                    ->map(static fn (mixed $value): string => (string) $value)->all());
            });
        } catch (QueryException) {
            return null;
        }
    }

    /**
     * One call to realtime_visible_keys() (migration of this package) for
     * every subscriber. Null where the function is missing or refuses: the
     * caller falls back to one check per subscriber.
     */
    public function visibleKeysByUser(array $users, string $table, string $column, array $values): ?array
    {
        $visible = array_fill_keys(array_map('strval', array_keys($users)), []);

        if ($users === [] || $values === []) {
            return $visible;
        }

        $role = $this->rls->roleName('authenticated');
        $claims = [];

        foreach ($users as $id => $user) {
            $context = new RlsContext($role, $this->claimsOf($user) + ['role' => $role]);
            $claims[] = json_encode((string) $id, JSON_THROW_ON_ERROR).':'.$context->claimsJson();
        }

        $keys = '{'.implode(',', array_map(
            static fn (int|string $value): string => '"'.addcslashes((string) $value, '"\\').'"',
            $values,
        )).'}';

        $connection = $this->rls->connection();

        try {
            // A savepoint: a refusal gives the role and the claims back and
            // leaves the transaction of the batch usable.
            $connection->beginTransaction();

            try {
                $rows = $connection->select(
                    'select subscriber, visible_key from public.realtime_visible_keys(?::regclass, ?, ?::text[], ?::jsonb, ?, ?)',
                    [$this->qualified($table), Sql::name($column), $keys, '{'.implode(',', $claims).'}', $role, RlsManager::CLAIMS_SETTING],
                );
                $connection->commit();
            } catch (QueryException $exception) {
                $connection->rollBack();

                throw $exception;
            }
        } catch (QueryException) {
            return null;
        }

        foreach ($rows as $row) {
            $visible[(string) $row->subscriber][] = (string) $row->visible_key;
        }

        return $visible;
    }

    /**
     * The claims of a subscriber, kept for a moment: a burst of changes is
     * checked for the same accounts again and again, and building the claims
     * (roles, permissions) cost more than the check itself. The moment is
     * short (config realtime.subscriber_cache_ms, 2 s by default) so a role
     * taken away stops counting almost at once.
     *
     * @return array<string, mixed>
     */
    protected function claimsOf(Authenticatable $user): array
    {
        $id = (string) $user->getAuthIdentifier();
        $now = microtime(true);
        $ttl = max(0, (int) $this->config->get('realtime.subscriber_cache_ms', 2000)) / 1000;

        if (isset($this->claims[$id]) && $now - $this->claims[$id][0] < $ttl) {
            return $this->claims[$id][1];
        }

        if (count($this->claims) > 5000) {
            $this->claims = [];
        }

        return ($this->claims[$id] = [$now, $this->rls->claimsForUser($user)])[1];
    }

    public function readableColumns(string $table): array
    {
        $rows = $this->rls->connection()->select(<<<'SQL'
            select c.column_name
            from information_schema.columns c
            where c.table_schema = 'public'
              and c.table_name = ?
              and pg_catalog.has_column_privilege(?, ?::regclass, c.column_name::text, 'SELECT')
            order by c.ordinal_position
            SQL, [$this->prefixed($table), $this->rls->roleName('authenticated'), $this->qualified($table)]);

        return array_values(array_map(static fn (stdClass $row): string => (string) $row->column_name, $rows));
    }

    protected function qualified(string $table): string
    {
        return Sql::identifier('public.'.$this->prefixed($table));
    }

    protected function prefixed(string $table): string
    {
        $connection = $this->rls->connection();
        $prefix = $connection instanceof Connection ? $connection->getTablePrefix() : '';

        return $prefix.$table;
    }
}
