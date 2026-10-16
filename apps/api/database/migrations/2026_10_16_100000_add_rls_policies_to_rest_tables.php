<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\Schema\PolicyBuilder;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * Row Level Security on the tables served by /rest/v1 (config/rest.php):
 * the Orion policies, transcribed as PostgreSQL policies, so that every
 * access path running under the `authenticated` role (Orion through the
 * `rls` middleware, Eloquent under Rls::asUser(), raw SQL after
 * `SET LOCAL ROLE authenticated`) gets the same rows.
 *
 * - Reference tables (OrionPolicyService, phase 3): every authenticated
 *   account reads every row, only the `admin` role inserts, updates or deletes.
 * - users (UserPolicy): a member reads and updates their own row only,
 *   administrators read and write every row, and nobody deletes themselves.
 *   Row policies do not know columns, so `authenticated` is additionally
 *   limited to UPDATE the profile columns (config rls.grants.exposed.users):
 *   a member cannot set is_blocked, email_verified_at, password, otp_* or
 *   session_* on their own row, whatever the path.
 * - `anon` gets no policy: with RLS enabled and no policy, PostgreSQL returns
 *   no row and refuses every write (deny by default), which matches the Orion
 *   policies refusing a null user. `service_role` bypasses RLS (BYPASSRLS).
 *
 * The database is stricter than the application on purpose: the account
 * state an administrator changes (blocking, the password and verification
 * written when an account is created) is not covered by these grants. The
 * classic /api routes write it as the connection role (table owner, outside
 * any RLS context) and UsersController writes it under the service role
 * when it serves /rest/v1. A SQL client connected as `authenticated` with an
 * admin claim cannot.
 *
 * Design borrowed from Supabase:
 * - https://supabase.com/docs/guides/database/postgres/row-level-security :
 *   one policy per command and per role (`to authenticated`), auth.uid()
 *   wrapped in `(select ...)` so it is evaluated once per statement;
 * - https://supabase.com/docs/guides/database/postgres/custom-claims-and-role-based-access-control-rbac :
 *   the role check reads the JWT claims (auth.has_role('admin') on
 *   app_metadata.roles, published by the rls middleware from spatie) instead
 *   of joining the role tables inside the policy.
 *
 * Reversible: down() drops exactly these policies, disables RLS again and
 * gives `authenticated` back the whole-table UPDATE on users.
 *
 * RLS is not FORCEd: the table owner keeps seeing every row, which is what the
 * classic /api routes (no RLS context, connection role) rely on. up() therefore
 * refuses to run when the connection role is neither the owner of every table
 * nor a superuser / BYPASSRLS role: enabling RLS would otherwise hide every
 * row from /api.
 */
return new class extends Migration
{
    /**
     * Tables whose Orion policy is OrionPolicyService (read by any account,
     * written by administrators).
     */
    private const REFERENCE_TABLES = ['categories', 'countries', 'menus', 'modules', 'roles', 'permissions'];

    private const IS_ADMIN = "(select auth.has_role('admin'))";

    private const IS_SELF = '(select auth.uid()) = id';

    public function up(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        $this->assertConnectionRoleBypassesRls();

        foreach ($this->tables() as $table) {
            Rls::enable($table);
        }

        foreach ($this->policies() as $policy) {
            $policy->create();
        }

        $this->restrictUsersUpdateToProfileColumns();
    }

    public function down(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        // Mirrors up(): the whole-table UPDATE is only given back when up()
        // narrowed it to the profile columns.
        if ($this->profileColumns() !== []) {
            $authenticated = $this->authenticatedRole();
            Rls::revoke('users', [$authenticated], ['update']);
            Rls::expose('users', [$authenticated], ['update']);
        }

        foreach ($this->policies() as $policy) {
            Rls::dropPolicy($policy->table(), $policy->name());
        }

        foreach ($this->tables() as $table) {
            Rls::disable($table);
        }
    }

    /**
     * The connection role must keep seeing every row once RLS is on: it owns
     * the tables (RLS is not forced), or it is a superuser / BYPASSRLS role.
     * Anything else would make the classic /api routes blind, silently.
     *
     * @throws RuntimeException
     */
    private function assertConnectionRoleBypassesRls(): void
    {
        $connection = Schema::getConnection();
        $role = $connection->selectOne('select current_user as role, rolsuper, rolbypassrls from pg_catalog.pg_roles where rolname = current_user');

        if ($role === null) {
            throw new RuntimeException('rls: unable to read the connection role from pg_roles.');
        }

        if ($role->rolsuper || $role->rolbypassrls) {
            return;
        }

        $prefix = $connection->getTablePrefix();

        foreach ($this->tables() as $table) {
            $owner = $connection->selectOne(
                'select pg_catalog.pg_get_userbyid(c.relowner) as owner, pg_catalog.pg_has_role(current_user, c.relowner, \'usage\') as is_owner'
                .' from pg_catalog.pg_class c where c.oid = ?::regclass',
                [Sql::identifier($prefix.$table)],
            );

            if ($owner === null || $owner->is_owner) {
                continue;
            }

            throw new RuntimeException(sprintf(
                'rls: table %s is owned by role "%s", not by the connection role "%s" (neither superuser nor BYPASSRLS).'
                .' Once row level security is enabled, the classic /api routes (which run as "%3$s" outside any RLS context) would see no row.'
                .' Either `alter table %1$s owner to "%3$s"` or, as a superuser, `alter role "%3$s" bypassrls`, then run the migration again.',
                $prefix.$table,
                (string) $owner->owner,
                (string) $role->role,
            ));
        }
    }

    /**
     * Column-level UPDATE on users for `authenticated`: the list is the one of
     * config rls.grants.exposed.users (single source, so `rls:sync-grants`
     * applies the same privileges). A missing or whole-table entry leaves the
     * table-level grant untouched.
     */
    private function restrictUsersUpdateToProfileColumns(): void
    {
        $columns = $this->profileColumns();

        if ($columns === []) {
            return;
        }

        $authenticated = $this->authenticatedRole();
        Rls::revoke('users', [$authenticated], ['update']);
        Rls::expose('users', [$authenticated], ['update' => $columns]);
    }

    /**
     * @return list<string>
     */
    private function profileColumns(): array
    {
        $privileges = config('rls.grants.exposed.users.'.$this->authenticatedRole())
            ?? config('rls.grants.exposed.users.authenticated');

        $columns = is_array($privileges) ? ($privileges['update'] ?? null) : null;

        return is_array($columns) ? array_values(array_map(fn ($column): string => (string) $column, $columns)) : [];
    }

    /**
     * @return list<string>
     */
    private function tables(): array
    {
        return [...self::REFERENCE_TABLES, 'users'];
    }

    /**
     * @return list<PolicyBuilder>
     */
    private function policies(): array
    {
        $authenticated = $this->authenticatedRole();
        $policies = [];

        foreach (self::REFERENCE_TABLES as $table) {
            $policies[] = Rls::policy($table, "{$table}_select_authenticated")
                ->for('select')->to($authenticated)->using('true');
            $policies[] = Rls::policy($table, "{$table}_insert_admin")
                ->for('insert')->to($authenticated)->withCheck(self::IS_ADMIN);
            $policies[] = Rls::policy($table, "{$table}_update_admin")
                ->for('update')->to($authenticated)->usingAndCheck(self::IS_ADMIN);
            $policies[] = Rls::policy($table, "{$table}_delete_admin")
                ->for('delete')->to($authenticated)->using(self::IS_ADMIN);
        }

        $selfOrAdmin = self::IS_SELF.' or '.self::IS_ADMIN;

        $policies[] = Rls::policy('users', 'users_select_self_or_admin')
            ->for('select')->to($authenticated)->using($selfOrAdmin);
        $policies[] = Rls::policy('users', 'users_insert_admin')
            ->for('insert')->to($authenticated)->withCheck(self::IS_ADMIN);
        $policies[] = Rls::policy('users', 'users_update_self_or_admin')
            ->for('update')->to($authenticated)->usingAndCheck($selfOrAdmin);
        // UserPolicy::delete: an administrator, never on their own account.
        $policies[] = Rls::policy('users', 'users_delete_admin_not_self')
            ->for('delete')->to($authenticated)->using(self::IS_ADMIN.' and (select auth.uid()) <> id');

        return $policies;
    }

    private function authenticatedRole(): string
    {
        return (string) config('rls.roles.authenticated', 'authenticated');
    }

    private function isPostgres(): bool
    {
        return Schema::getConnection()->getDriverName() === 'pgsql';
    }
};
