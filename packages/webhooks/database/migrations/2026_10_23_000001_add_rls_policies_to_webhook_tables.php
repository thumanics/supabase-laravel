<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\Schema\PolicyBuilder;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * Row Level Security on the webhooks tables, after the pattern of
 * add_rls_policies_to_storage_tables: administrators only.
 *
 * A webhook holds a target URL and a signing secret (encrypted by the
 * model, so even a reader of the row gets ciphertext) and a delivery holds
 * full rows of the published tables: under a user's role (/rest/v1, SQL run
 * through Rls::asUser) only the roles of `webhooks.admin_roles`
 * (auth.has_role(), from the JWT claims) read or write them; service_role
 * reads and writes everything. anon never sees them.
 *
 * Supabase keeps its hooks in `supabase_functions.hooks`, a schema that is
 * not exposed to the API roles at all
 * (https://supabase.com/docs/guides/database/webhooks); here the tables
 * are exposed to administrators so the Studio can manage them through the
 * same API as every other table.
 *
 * RLS is not FORCEd: the connection role (owner) keeps every row, which the
 * outbox consumer and the delivery jobs rely on.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        Rls::assertConnectionRoleKeepsEveryRow($this->tables(), 'the outbox consumer and the delivery jobs of packages/webhooks');

        foreach ($this->tables() as $table) {
            Rls::expose($table, [$this->role('authenticated')], ['select', 'insert', 'update', 'delete']);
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
            Rls::revoke($table, [$this->role('authenticated')]);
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

        foreach ($this->tables() as $table) {
            $policies[] = Rls::policy($table, "{$table}_admin")
                ->for('all')->to($authenticated)->usingAndCheck($isAdmin);
            $policies[] = Rls::policy($table, "{$table}_service_role")
                ->for('all')->to($service)->usingAndCheck('true');
        }

        return $policies;
    }

    /**
     * `(select auth.has_role('admin'))` for each role of webhooks.admin_roles
     * (no role: nobody is administrator).
     */
    private function isAdmin(): string
    {
        $checks = array_map(
            static fn (mixed $role): string => '(select auth.has_role('.Sql::literal((string) $role).'))',
            array_values((array) config('webhooks.admin_roles', ['admin'])),
        );

        return $checks === [] ? 'false' : '('.implode(' or ', $checks).')';
    }

    /**
     * @return list<string>
     */
    private function tables(): array
    {
        return [
            (string) config('webhooks.tables.webhooks', 'webhooks'),
            (string) config('webhooks.tables.deliveries', 'webhook_deliveries'),
        ];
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
