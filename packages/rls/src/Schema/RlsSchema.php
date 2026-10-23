<?php

namespace SupabaseLaravel\Rls\Schema;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use RuntimeException;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * DDL helpers for migrations (RLS switches, policies, grants). Every method
 * executes immediately on the configured connection, so call them after the
 * table exists (after Schema::create()).
 */
class RlsSchema
{
    public function __construct(
        protected ConnectionResolverInterface $db,
        protected Repository $config,
    ) {}

    /**
     * ALTER TABLE ... ENABLE ROW LEVEL SECURITY (optionally FORCE, which also
     * applies policies to the table owner).
     */
    public function enable(string $table, bool $force = false): void
    {
        $this->statement(sprintf('alter table %s enable row level security', $this->table($table)));

        if ($force) {
            $this->statement(sprintf('alter table %s force row level security', $this->table($table)));
        }
    }

    public function disable(string $table): void
    {
        $this->statement(sprintf('alter table %s no force row level security', $this->table($table)));
        $this->statement(sprintf('alter table %s disable row level security', $this->table($table)));
    }

    /**
     * Start a policy; finish with ->create().
     */
    public function policy(string $table, ?string $name = null): PolicyBuilder
    {
        return new PolicyBuilder($table, $name, fn (string $sql) => $this->statement($sql), $this->prefix());
    }

    public function dropPolicy(string $table, string $name): void
    {
        $this->statement((new PolicyBuilder($table, $name))->dropSql($this->prefix()));
    }

    /**
     * Grant table privileges to roles (which tables a role can reach; RLS then
     * filters the rows). Defaults: select/insert/update/delete to anon and
     * authenticated. A privilege keyed by name is restricted to columns:
     * ['select', 'update' => ['first_name']] grants SELECT on the table and
     * UPDATE on first_name only. Sequence usage is covered by the package
     * default privileges.
     *
     * @param  string|list<string>|null  $roles
     * @param  array<int|string, string|list<string>>  $privileges
     */
    public function expose(string $table, string|array|null $roles = null, array $privileges = ['select', 'insert', 'update', 'delete']): void
    {
        $roles = $this->normalizeRoles($roles);

        $this->statement(sprintf(
            'grant %s on table %s to %s',
            Sql::privileges($privileges),
            $this->table($table),
            Sql::roles($roles),
        ));
    }

    /**
     * Revoke privileges of the roles on the table: every privilege by default,
     * or only the given ones (a table-level revoke also drops the matching
     * column-level grants).
     *
     * @param  string|list<string>|null  $roles
     * @param  list<string>|null  $privileges
     */
    public function revoke(string $table, string|array|null $roles = null, ?array $privileges = null): void
    {
        $this->statement(sprintf(
            'revoke %s on table %s from %s',
            $privileges === null ? 'all' : Sql::privileges($privileges),
            $this->table($table),
            Sql::roles($this->normalizeRoles($roles)),
        ));
    }

    /**
     * Guard for a migration that enables RLS (without FORCE) on tables the
     * application keeps reading as the connection role, outside any RLS
     * context: that role must keep seeing every row, i.e. own every table
     * (or be a member of the owning role), or be a superuser / BYPASSRLS
     * role. Anything else would silently hide every row from the code paths
     * named by $reason once the policies are in place.
     *
     * @param  list<string>  $tables  unprefixed table names
     * @param  string  $reason  who goes blind otherwise, e.g. "the classic /api routes"
     *
     * @throws RuntimeException when the connection role would lose rows on one of the tables
     */
    public function assertConnectionRoleKeepsEveryRow(array $tables, string $reason): void
    {
        $connection = $this->connection();
        /** @var object{role: string, rolsuper: bool, rolbypassrls: bool}|null $role */
        $role = $connection->selectOne('select current_user as role, rolsuper, rolbypassrls from pg_catalog.pg_roles where rolname = current_user');

        if (! is_object($role)) {
            throw new RuntimeException('rls: unable to read the connection role from pg_roles.');
        }

        if ($role->rolsuper || $role->rolbypassrls) {
            return;
        }

        foreach ($tables as $table) {
            /** @var object{owner: string, is_owner: bool}|null $owner */
            $owner = $connection->selectOne(
                'select pg_catalog.pg_get_userbyid(c.relowner) as owner, pg_catalog.pg_has_role(current_user, c.relowner, \'usage\') as is_owner'
                .' from pg_catalog.pg_class c where c.oid = to_regclass(?)',
                [$this->table($table)],
            );

            // A table that does not exist yet has no owner to check.
            if (! is_object($owner) || $owner->is_owner) {
                continue;
            }

            throw new RuntimeException(sprintf(
                'rls: table %1$s is owned by role "%2$s", not by the connection role "%3$s" (neither superuser nor BYPASSRLS).'
                .' Once row level security is enabled, %4$s (which run as "%3$s" outside any RLS context) would see no row.'
                .' Either `alter table %1$s owner to "%3$s"` or, as a superuser, `alter role "%3$s" bypassrls`, then run the migration again.',
                $this->table($table),
                (string) $owner->owner,
                (string) $role->role,
                $reason,
            ));
        }
    }

    /**
     * Apply the grants listed in config (`rls.grants.exposed` / `rls.grants.internal`)
     * to the tables that exist. Returns the tables that were granted.
     *
     * @return array<string, list<string>> table => roles granted
     */
    public function syncGrants(bool $prune = false): array
    {
        $granted = [];
        $plan = $this->grantPlan();

        foreach ($plan as $table => $byRole) {
            if (! $this->connection()->getSchemaBuilder()->hasTable($table)) {
                continue;
            }

            foreach ($byRole as $role => $privileges) {
                // Config is authoritative for listed tables: reset then grant.
                $this->revoke($table, [$role]);
                $this->expose($table, [$role], $privileges);
                $granted[$table][] = $role;
            }
        }

        if ($prune) {
            $userRoles = [$this->roleName('anon'), $this->roleName('authenticated')];

            foreach ($this->connection()->getSchemaBuilder()->getTableListing(null, false) as $table) {
                if (! array_key_exists($table, $plan) && $table !== 'migrations') {
                    $this->revoke($table, $userRoles);
                }
            }
        }

        return $granted;
    }

    /**
     * Normalised view of the configured grants: table => role => privileges.
     * A privilege keyed by name in config (`'update' => ['first_name']`) is
     * kept as such: it is a column-level grant (see expose()).
     *
     * @return array<string, array<string, array<int|string, string|list<string>>>>
     */
    public function grantPlan(): array
    {
        $plan = [];
        $defaultRoles = [$this->roleName('anon'), $this->roleName('authenticated')];
        $defaultPrivileges = ['select', 'insert', 'update', 'delete'];

        foreach (['exposed', 'internal'] as $group) {
            $entries = (array) $this->config->get("rls.grants.{$group}", []);

            foreach ($entries as $key => $value) {
                if (is_int($key)) {
                    $plan[(string) $value] = array_fill_keys($defaultRoles, $defaultPrivileges);

                    continue;
                }

                $roles = [];

                foreach ((array) $value as $roleKey => $roleValue) {
                    if (is_int($roleKey)) {
                        $roles[$this->resolveRole((string) $roleValue)] = $defaultPrivileges;
                    } else {
                        $roles[$this->resolveRole((string) $roleKey)] = $this->normalizePrivileges((array) $roleValue);
                    }
                }

                $plan[(string) $key] = $roles;
            }
        }

        return $plan;
    }

    /**
     * Privileges as expose() expects them: whole-table privileges re-indexed,
     * column-level ones (string key) kept with their column list.
     *
     * @param  array<int|string, mixed>  $privileges
     * @return array<int|string, string|list<string>>
     */
    protected function normalizePrivileges(array $privileges): array
    {
        $normalized = [];

        foreach ($privileges as $key => $value) {
            if (is_int($key)) {
                $normalized[] = (string) $value;
            } else {
                $normalized[$key] = array_values(array_map(fn ($column): string => (string) $column, (array) $value));
            }
        }

        return $normalized;
    }

    /**
     * Accepts a config key ('anon', 'authenticated', 'service') or a literal role name.
     */
    public function resolveRole(string $role): string
    {
        $configured = $this->config->get("rls.roles.{$role}");

        return is_string($configured) && $configured !== '' ? $configured : $role;
    }

    public function roleName(string $key): string
    {
        return (string) $this->config->get("rls.roles.{$key}", $key === 'service' ? 'service_role' : $key);
    }

    public function connection(): ConnectionInterface
    {
        $name = $this->config->get('rls.connection');

        return $this->db->connection(is_string($name) && $name !== '' ? $name : null);
    }

    public function prefix(): string
    {
        return (string) $this->connection()->getTablePrefix();
    }

    protected function table(string $table): string
    {
        return Sql::identifier($this->prefix().$table);
    }

    /**
     * @param  string|list<string>|null  $roles
     * @return list<string>
     */
    protected function normalizeRoles(string|array|null $roles): array
    {
        if ($roles === null) {
            return [$this->roleName('anon'), $this->roleName('authenticated')];
        }

        return array_values(array_map(fn ($role) => $this->resolveRole((string) $role), (array) $roles));
    }

    protected function statement(string $sql): void
    {
        $this->connection()->statement($sql);
    }
}
