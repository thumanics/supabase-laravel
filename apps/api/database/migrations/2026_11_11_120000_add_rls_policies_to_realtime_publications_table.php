<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Realtime\Publications\StoredPublications;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\Schema\PolicyBuilder;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * Row Level Security on `realtime_publications`, the tables an
 * administrator published from the Studio (/realtime/v1/admin/publications,
 * the dashboard side of the `supabase_realtime` publication:
 * https://supabase.com/docs/guides/realtime/postgres-changes).
 *
 * - administrators (auth.has_role() on the roles of `realtime.admin_roles`)
 *   read; nobody else sees a row, whatever the path (Eloquent under
 *   Rls::asUser(), SQL under `SET LOCAL ROLE authenticated`). They create
 *   and delete through the admin API only, which runs as the connection
 *   role after the checks of its Form Request: no write policy for
 *   `authenticated`, so the Data API can never bypass those checks;
 * - service_role reads and writes everything;
 * - the listener (`realtime:listen`) and the admin API read as the
 *   connection role, outside any RLS context.
 *
 * Reversible: down() drops these policies, disables RLS and revokes what
 * up() granted. RLS is not FORCEd: up() refuses to run when the connection
 * role would lose rows (neither owner nor superuser / BYPASSRLS).
 */
return new class extends Migration
{
    private const TABLE = StoredPublications::TABLE;

    public function up(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        Rls::assertConnectionRoleKeepsEveryRow([self::TABLE], 'the realtime listener');

        Rls::expose(self::TABLE, [$this->role('authenticated')]);
        Rls::enable(self::TABLE);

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

        Rls::disable(self::TABLE);
        Rls::revoke(self::TABLE, [$this->role('anon'), $this->role('authenticated')]);
    }

    /**
     * @return list<PolicyBuilder>
     */
    private function policies(): array
    {
        return [
            Rls::policy(self::TABLE, self::TABLE.'_admin')
                ->for('select')->to($this->role('authenticated'))->using($this->isAdmin()),
            Rls::policy(self::TABLE, self::TABLE.'_service_role')
                ->for('all')->to($this->role('service'))->usingAndCheck('true'),
        ];
    }

    /**
     * `(select auth.has_role('admin'))` for each role of
     * realtime.admin_roles (no role: nobody is administrator).
     */
    private function isAdmin(): string
    {
        $checks = array_map(
            static fn (mixed $role): string => '(select auth.has_role('.Sql::literal((string) $role).'))',
            array_values((array) config('realtime.admin_roles', ['admin'])),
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
