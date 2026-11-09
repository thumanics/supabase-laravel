<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\Schema\PolicyBuilder;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * Row Level Security on `storage_object_links` (packages/storage,
 * Concerns\HasStorageObjects): the rows that attach a storage object to a
 * field of an entity (users.photo first). Same pattern as
 * add_rls_policies_to_storage_tables: the Laravel rule, transcribed as
 * PostgreSQL policies `to authenticated`, so that /api (connection role),
 * /rest/v1 and Eloquent under Rls::asUser() (authenticated role) and raw SQL
 * get the same rows.
 *
 * Rule: a link follows its object. The owner of the object (owner_id =
 * auth.uid()) and the storage administrators read, create, detach and delete
 * the links of that object; nobody else sees them. The sub-select on
 * storage_objects runs under that table's own policies, so a link to an
 * object the caller cannot see cannot be written (the application rule:
 * Rules\StorageObjectRef only accepts a reference the caller owns, read
 * under their role). anon gets nothing, service_role everything.
 *
 * Design borrowed from Supabase Storage
 * (https://supabase.com/docs/guides/storage/security/access-control):
 * ownership compared with auth.uid(), `(select ...)` evaluated once per
 * statement, and policies that join storage.objects to decide.
 *
 * Reversible: down() drops these policies, disables RLS and revokes the
 * grants (deny by default). up() refuses to run when the connection role
 * does not keep every row, like the storage migration.
 */
return new class extends Migration
{
    private const TABLE = 'storage_object_links';

    private const UID = '(select auth.uid())::text';

    public function up(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        Rls::assertConnectionRoleKeepsEveryRow([self::TABLE], 'the /api routes and the pruning command');

        Rls::expose(self::TABLE, [$this->role('authenticated')], ['select', 'insert', 'update', 'delete']);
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
        Rls::revoke(self::TABLE, [$this->role('authenticated')]);
    }

    /**
     * @return list<PolicyBuilder>
     */
    private function policies(): array
    {
        $authenticated = $this->role('authenticated');
        $service = $this->role('service');
        $prefix = Schema::getConnection()->getTablePrefix();

        $ownsObject = sprintf(
            'exists (select 1 from %s o where o.id = %s.object_id and (o.owner_id = %s or %s))',
            Sql::identifier($prefix.'storage_objects'),
            Sql::identifier($prefix.self::TABLE),
            self::UID,
            $this->isAdmin(),
        );

        return [
            Rls::policy(self::TABLE, 'storage_object_links_select_owner_or_admin')
                ->for('select')->to($authenticated)->using($ownsObject),
            Rls::policy(self::TABLE, 'storage_object_links_insert_owner_or_admin')
                ->for('insert')->to($authenticated)->withCheck($ownsObject),
            Rls::policy(self::TABLE, 'storage_object_links_update_owner_or_admin')
                ->for('update')->to($authenticated)->usingAndCheck($ownsObject),
            Rls::policy(self::TABLE, 'storage_object_links_delete_owner_or_admin')
                ->for('delete')->to($authenticated)->using($ownsObject),
            Rls::policy(self::TABLE, 'storage_object_links_service_role')
                ->for('all')->to($service)->usingAndCheck('true'),
        ];
    }

    /**
     * `(select auth.has_role('admin'))` for each role of
     * supabase-storage.admin_roles (no role: nobody is administrator).
     */
    private function isAdmin(): string
    {
        $checks = array_map(
            static fn (mixed $role): string => '(select auth.has_role('.Sql::literal((string) $role).'))',
            array_values((array) config('supabase-storage.admin_roles', ['admin'])),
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
