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
     * The secret columns of the table (`rls.grants.secret_columns`) stay
     * hidden from anon / authenticated: see hideSecretColumns().
     *
     * @param  string|list<string>|null  $roles
     * @param  array<int|string, string|list<string>>  $privileges
     */
    public function expose(string $table, string|array|null $roles = null, array $privileges = ['select', 'insert', 'update', 'delete']): void
    {
        $this->grant($table, $this->normalizeRoles($roles), $privileges);

        if (array_key_exists($table, $this->secretColumns())) {
            $this->hideSecretColumns($table);
        }
    }

    /**
     * Columns anon / authenticated never read (`rls.grants.secret_columns`:
     * users.password, personal_access_tokens.token, webhooks.secret...), on
     * a table they may otherwise read, Row Level Security or not: a role
     * that may SELECT one of them loses SELECT on the table and gets it back
     * on every OTHER column, the column privileges Supabase recommends for a
     * secret (https://supabase.com/docs/guides/database/postgres/column-level-security).
     * A `select *` of these roles is then refused: the models of these
     * tables name their columns under them (Eloquent\PermittedColumnsQuery).
     *
     * Every column but the secret ones is granted, whatever the role read
     * before: a table listed here is read whole minus its secrets, so do not
     * list one whose SELECT is limited to some columns on purpose. A column
     * added later is not readable by these roles until the next sync (or
     * Rls::expose() of the table, or this method), which grants it to a role
     * that reads the other columns. A grant to PUBLIC is not touched.
     *
     * Idempotent: a role that reads every column but the secret ones, or no
     * column at all, is left alone.
     *
     * @return array<string, list<string>> table => roles whose grant changed
     */
    public function hideSecretColumns(?string $table = null): array
    {
        $changed = [];

        foreach ($this->secretColumns() as $name => $secrets) {
            if ($table !== null && $name !== $table) {
                continue;
            }

            foreach ([$this->roleName('anon'), $this->roleName('authenticated')] as $role) {
                if ($this->hideColumnsFrom($name, $role, $secrets)) {
                    $changed[$name][] = $role;
                }
            }
        }

        return $changed;
    }

    /**
     * `rls.grants.secret_columns`, normalised: table => columns.
     *
     * @return array<string, list<string>>
     */
    public function secretColumns(): array
    {
        $tables = [];

        foreach ((array) $this->config->get('rls.grants.secret_columns', []) as $table => $columns) {
            $columns = array_values(array_map(fn ($column): string => (string) $column, (array) $columns));

            if (is_string($table) && $columns !== []) {
                $tables[$table] = $columns;
            }
        }

        return $tables;
    }

    /**
     * @param  list<string>  $secrets
     */
    protected function hideColumnsFrom(string $table, string $role, array $secrets): bool
    {
        $rows = $this->connection()->select(<<<'SQL'
            select a.attname as name, pg_catalog.has_column_privilege(r.oid, a.attrelid, a.attnum, 'SELECT') as readable
            from pg_catalog.pg_attribute a
            join pg_catalog.pg_roles r on r.rolname = ?
            where a.attrelid = pg_catalog.to_regclass(?) and a.attnum > 0 and not a.attisdropped
            order by a.attnum
            SQL, [$role, $this->table($table)]);

        $readsSecret = false;
        $readsOther = false;
        $missesOther = false;
        $others = [];

        foreach ($rows as $row) {
            $name = (string) $row->name;

            if (in_array($name, $secrets, true)) {
                $readsSecret = $readsSecret || (bool) $row->readable;
            } else {
                $others[] = $name;
                $readsOther = $readsOther || (bool) $row->readable;
                $missesOther = $missesOther || ! (bool) $row->readable;
            }
        }

        if (! $readsSecret && ! ($readsOther && $missesOther)) {
            return false;
        }

        $this->revoke($table, [$role], ['select']);

        if ($others !== []) {
            $this->grant($table, [$role], ['select' => $others]);
        }

        return true;
    }

    /**
     * @param  list<string>  $roles
     * @param  array<int|string, string|list<string>>  $privileges
     */
    protected function grant(string $table, array $roles, array $privileges): void
    {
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
     * to the tables that exist, then hide the secret columns
     * (`rls.grants.secret_columns`) of every table, listed or granted
     * elsewhere (a package migration). Returns the tables that were granted.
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

        $this->hideSecretColumns();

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
