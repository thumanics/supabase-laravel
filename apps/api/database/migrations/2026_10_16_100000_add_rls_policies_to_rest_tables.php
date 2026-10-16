<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\Schema\PolicyBuilder;

/**
 * Row Level Security on the tables served by /rest/v1 (config/rest.php):
 * the Orion policies, transcribed as PostgreSQL policies so the database
 * enforces the same rules whatever the access path (Orion, Eloquent, raw SQL
 * under `SET LOCAL ROLE authenticated`).
 *
 * - Reference tables (OrionPolicyService, phase 3): every authenticated
 *   account reads every row, only the `admin` role inserts, updates or deletes.
 * - users (UserPolicy): a member reads and updates their own row only,
 *   administrators read and write every row, and nobody deletes themselves.
 * - `anon` gets no policy: with RLS enabled and no policy, PostgreSQL returns
 *   no row and refuses every write (deny by default), which matches the Orion
 *   policies refusing a null user. `service_role` bypasses RLS (BYPASSRLS).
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
 * Reversible: down() drops exactly these policies and disables RLS again.
 * RLS is not FORCEd: the table owner (the migration/connection role used by
 * the classic /api routes) keeps seeing every row.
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

        foreach ($this->tables() as $table) {
            Rls::enable($table);
        }

        foreach ($this->policies() as $policy) {
            $policy->create();
        }
    }

    public function down(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        foreach ($this->policies() as $policy) {
            Rls::dropPolicy($policy->table(), $policy->name());
        }

        foreach ($this->tables() as $table) {
            Rls::disable($table);
        }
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
