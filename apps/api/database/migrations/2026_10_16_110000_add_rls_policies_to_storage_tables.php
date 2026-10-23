<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Rls\Schema\PolicyBuilder;
use SupabaseLaravel\Rls\Support\Sql;

/**
 * Row Level Security on the packages/storage tables, used by the RLS mode of
 * /storage/v1 (config/supabase-storage.php `rls.enabled`): the authenticated
 * storage routes run under `SET LOCAL ROLE authenticated` + claims and these
 * policies decide which bucket / object rows the caller reads and writes,
 * whatever the path (/storage/v1, Eloquent under Rls::asUser(), direct SQL).
 *
 * The rules are those of the Laravel policies of the package (BucketPolicy,
 * StorageObjectPolicy), so both modes answer the same:
 * - storage_buckets: public buckets are readable by everybody (anon
 *   included), a private bucket by its owner and the storage administrators,
 *   a bucket open to member uploads (allow_member_uploads) by every
 *   authenticated account; only administrators create, change or delete
 *   buckets.
 * - storage_objects: objects of a public bucket are readable by everybody;
 *   the owner and the administrators read, update and delete an object. A
 *   row is written (insert, and the new row of an update: overwrite, move)
 *   only into a bucket the caller sees and that takes their writes: a bucket
 *   they own, a bucket open to member uploads, or any bucket for an
 *   administrator. A public bucket only opens reads. An insert is made as
 *   its owner only (owner_id = auth.uid()): nobody creates a row in someone
 *   else's name. A bucket that must be narrower gets an extra RESTRICTIVE
 *   policy (packages/storage README), e.g. one folder per user.
 * - storage_resumable_uploads: a TUS upload belongs to its owner only.
 * - service_role reads and writes everything (also when the role was created
 *   without BYPASSRLS).
 * - storage_objects.version becomes unique: the bytes of an object live
 *   under its version, so a row may not point at the bytes of another one
 *   (deleting it would delete them).
 *
 * Administrators are the roles of `supabase-storage.admin_roles`, read from
 * the JWT claims (auth.has_role(), app_metadata.roles published by the rls
 * middleware from spatie/permission).
 *
 * Design borrowed from Supabase Storage:
 * - https://supabase.com/docs/guides/storage/security/access-control :
 *   storage.buckets / storage.objects protected by RLS policies, owner
 *   compared with auth.uid(), public buckets served without policy check by
 *   the public URL, signed URLs and service key bypassing RLS;
 * - https://supabase.com/docs/guides/storage/buckets/fundamentals : a public
 *   bucket only opens reads, uploads and deletes keep their policies;
 * - https://supabase.com/docs/guides/storage/security/access-control#policy-examples :
 *   upload policies that join storage.buckets (`bucket_id = '...'`) to
 *   choose who writes into which bucket;
 * - https://supabase.com/docs/guides/database/postgres/row-level-security :
 *   one policy per command and role, auth.uid() wrapped in `(select ...)`.
 *
 * Reversible: down() drops these policies and the unique index, disables RLS
 * and revokes from anon / authenticated what up() granted (deny by default).
 *
 * RLS is not FORCEd: the table owner keeps every row, which is what the public
 * and signed URL routes (no RLS context, connection role) and the console
 * commands rely on. up() therefore refuses to run when the connection role is
 * neither the owner of the tables nor a superuser / BYPASSRLS role.
 */
return new class extends Migration
{
    private const TABLES = ['storage_buckets', 'storage_objects', 'storage_resumable_uploads'];

    private const UID = '(select auth.uid())::text';

    public function up(): void
    {
        if (! $this->isPostgres()) {
            return;
        }

        $this->assertConnectionRoleBypassesRls();

        Schema::table('storage_objects', function (Blueprint $table): void {
            $table->unique('version', 'storage_objects_version_unique');
        });

        foreach ($this->grants() as $table => $byRole) {
            foreach ($byRole as $role => $privileges) {
                Rls::expose($table, [$role], $privileges);
            }
        }

        foreach (self::TABLES as $table) {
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
        }

        foreach ($this->grants() as $table => $byRole) {
            Rls::revoke($table, array_keys($byRole));
        }

        Schema::table('storage_objects', function (Blueprint $table): void {
            $table->dropUnique('storage_objects_version_unique');
        });
    }

    /**
     * Same privileges as config rls.grants.exposed (single rule, re-applied
     * by `rls:sync-grants`): anon reads, authenticated reads and writes, the
     * policies filter the rows. service_role already has every privilege.
     *
     * @return array<string, array<string, list<string>>>
     */
    private function grants(): array
    {
        $anon = $this->role('anon');
        $authenticated = $this->role('authenticated');
        $all = ['select', 'insert', 'update', 'delete'];

        return [
            'storage_buckets' => [$anon => ['select'], $authenticated => $all],
            'storage_objects' => [$anon => ['select'], $authenticated => $all],
            'storage_resumable_uploads' => [$authenticated => $all],
        ];
    }

    /**
     * @return list<PolicyBuilder>
     */
    private function policies(): array
    {
        $anon = $this->role('anon');
        $authenticated = $this->role('authenticated');
        $service = $this->role('service');
        $everybody = [$anon, $authenticated];

        $isAdmin = $this->isAdmin();
        $isOwner = 'owner_id = '.self::UID;
        $ownerOrAdmin = "{$isOwner} or {$isAdmin}";
        $prefix = Schema::getConnection()->getTablePrefix();
        $inPublicBucket = sprintf(
            'exists (select 1 from %s b where b.id = %s.bucket_id and b."public")',
            Sql::identifier($prefix.'storage_buckets'),
            Sql::identifier($prefix.'storage_objects'),
        );
        // The bucket takes the caller's writes. The sub-select runs under
        // the storage_buckets policies too: only a visible bucket counts.
        $inWritableBucket = sprintf(
            'exists (select 1 from %s b where b.id = %s.bucket_id and (b.owner_id = %s or b.allow_member_uploads or %s))',
            Sql::identifier($prefix.'storage_buckets'),
            Sql::identifier($prefix.'storage_objects'),
            self::UID,
            $isAdmin,
        );

        return [
            Rls::policy('storage_buckets', 'storage_buckets_select_public')
                ->for('select')->to($everybody)->using('"public"'),
            Rls::policy('storage_buckets', 'storage_buckets_select_owner_or_admin')
                ->for('select')->to($authenticated)->using($ownerOrAdmin),
            Rls::policy('storage_buckets', 'storage_buckets_select_member_uploads')
                ->for('select')->to($authenticated)->using('allow_member_uploads'),
            Rls::policy('storage_buckets', 'storage_buckets_insert_admin')
                ->for('insert')->to($authenticated)->withCheck($isAdmin),
            Rls::policy('storage_buckets', 'storage_buckets_update_admin')
                ->for('update')->to($authenticated)->usingAndCheck($isAdmin),
            Rls::policy('storage_buckets', 'storage_buckets_delete_admin')
                ->for('delete')->to($authenticated)->using($isAdmin),
            Rls::policy('storage_buckets', 'storage_buckets_service_role')
                ->for('all')->to($service)->usingAndCheck('true'),

            Rls::policy('storage_objects', 'storage_objects_select_public_bucket')
                ->for('select')->to($everybody)->using($inPublicBucket),
            Rls::policy('storage_objects', 'storage_objects_select_owner_or_admin')
                ->for('select')->to($authenticated)->using($ownerOrAdmin),
            Rls::policy('storage_objects', 'storage_objects_insert_owner')
                ->for('insert')->to($authenticated)->withCheck("{$isOwner} and {$inWritableBucket}"),
            Rls::policy('storage_objects', 'storage_objects_update_owner_or_admin')
                ->for('update')->to($authenticated)->using($ownerOrAdmin)->withCheck("({$ownerOrAdmin}) and {$inWritableBucket}"),
            Rls::policy('storage_objects', 'storage_objects_delete_owner_or_admin')
                ->for('delete')->to($authenticated)->using($ownerOrAdmin),
            Rls::policy('storage_objects', 'storage_objects_service_role')
                ->for('all')->to($service)->usingAndCheck('true'),

            Rls::policy('storage_resumable_uploads', 'storage_resumable_uploads_owner')
                ->for('all')->to($authenticated)->usingAndCheck($isOwner),
            Rls::policy('storage_resumable_uploads', 'storage_resumable_uploads_service_role')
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

    /**
     * The connection role must keep seeing every row once RLS is on: it owns
     * the tables (RLS is not forced), or it is a superuser / BYPASSRLS role.
     * Anything else would make the public and signed URL routes blind.
     *
     * @throws RuntimeException
     */
    private function assertConnectionRoleBypassesRls(): void
    {
        $connection = Schema::getConnection();
        $role = $connection->selectOne('select current_user as role, rolsuper, rolbypassrls from pg_catalog.pg_roles where rolname = current_user');

        if ($role === null) {
            throw new RuntimeException('storage rls: unable to read the connection role from pg_roles.');
        }

        if ($role->rolsuper || $role->rolbypassrls) {
            return;
        }

        $prefix = $connection->getTablePrefix();

        foreach (self::TABLES as $table) {
            $owner = $connection->selectOne(
                'select pg_catalog.pg_get_userbyid(c.relowner) as owner, pg_catalog.pg_has_role(current_user, c.relowner, \'usage\') as is_owner'
                .' from pg_catalog.pg_class c where c.oid = ?::regclass',
                [Sql::identifier($prefix.$table)],
            );

            if ($owner === null || $owner->is_owner) {
                continue;
            }

            throw new RuntimeException(sprintf(
                'storage rls: table %s is owned by role "%s", not by the connection role "%s" (neither superuser nor BYPASSRLS).'
                .' Once row level security is enabled, the public and signed URL routes (which run as "%3$s" outside any RLS context) would see no row.'
                .' Either `alter table %1$s owner to "%3$s"` or, as a superuser, `alter role "%3$s" bypassrls`, then run the migration again.',
                $prefix.$table,
                (string) $owner->owner,
                (string) $role->role,
            ));
        }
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
