<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\Schema\PolicyBuilder;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * Row Level Security on the packages/cron tables (the Supabase Cron
 * equivalent, https://supabase.com/docs/guides/cron): `cron_jobs` and
 * `cron_job_runs` belong to the administrators only, whatever the path
 * (/api/cron, /rest/v1 if ever exposed, Eloquent under Rls::asUser(),
 * direct SQL under `SET LOCAL ROLE authenticated`).
 *
 * - cron_jobs: administrators (auth.has_role() on the roles of
 *   `cron.admin_roles`) read, create, change and delete; nobody else sees a
 *   row. The scheduler (`schedule:run`) and the queue worker read and write
 *   as the connection role, outside any RLS context.
 * - cron_job_runs: same rule; the rows are written by the worker.
 * - service_role reads and writes everything.
 *
 * pg_cron grants its `cron` schema to the database owner only
 * (https://supabase.com/docs/guides/cron#install : "cron.job" is managed
 * through the Dashboard or SQL as a privileged role); this is the row-level
 * translation of that rule.
 *
 * Reversible: down() drops these policies, disables RLS and revokes from
 * anon / authenticated what up() granted (deny by default).
 *
 * RLS is not FORCEd: the table owner keeps every row, which the scheduler
 * and the worker rely on. up() refuses to run when the connection role is
 * neither the owner of the tables nor a superuser / BYPASSRLS role.
 */
return new class extends Migration
{
    private const TABLES = ['cron_jobs', 'cron_job_runs'];

    public function up(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        Rls::assertConnectionRoleKeepsEveryRow(self::TABLES, 'the scheduler and the queue worker');

        foreach (self::TABLES as $table) {
            Rls::expose($table, [$this->role('authenticated')]);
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

        foreach (self::TABLES as $table) {
            Rls::disable($table);
            Rls::revoke($table, [$this->role('anon'), $this->role('authenticated')]);
        }
    }

    /**
     * @return list<PolicyBuilder>
     */
    private function policies(): array
    {
        $authenticated = $this->role('authenticated');
        $service = $this->role('service');
        $isAdmin = $this->isAdmin();
        $policies = [];

        foreach (self::TABLES as $table) {
            $policies[] = Rls::policy($table, "{$table}_admin")
                ->for('all')->to($authenticated)->usingAndCheck($isAdmin);
            $policies[] = Rls::policy($table, "{$table}_service_role")
                ->for('all')->to($service)->usingAndCheck('true');
        }

        return $policies;
    }

    /**
     * `(select auth.has_role('admin'))` for each role of cron.admin_roles
     * (no role: nobody is administrator).
     */
    private function isAdmin(): string
    {
        $checks = array_map(
            static fn (mixed $role): string => '(select auth.has_role('.Sql::literal((string) $role).'))',
            array_values((array) config('cron.admin_roles', ['admin'])),
        );

        return $checks === [] ? 'false' : '('.implode(' or ', $checks).')';
    }

    private function role(string $key): string
    {
        return (string) config("rls.roles.{$key}", $key === 'service' ? 'service_role' : $key);
    }

    private function isPostgres(): bool
    {
        return Schema::getConnection()->getDriverName() === 'pgsql';
    }
};
