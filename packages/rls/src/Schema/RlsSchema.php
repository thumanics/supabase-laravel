<?php

namespace SupabaseLaravel\Rls\Schema;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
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
