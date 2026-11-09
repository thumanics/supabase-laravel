<?php

declare(strict_types=1);

namespace Tests\Feature\Storage;

use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use SupabaseLaravel\Rls\RlsManager;
use SupabaseLaravel\Storage\Exceptions\MissingRoleContextException;
use SupabaseLaravel\Storage\Models\ResumableUpload;
use SupabaseLaravel\Storage\Models\StorageObject;

/**
 * RLS mode of /storage/v1 (config/supabase-storage.php) and the policies of
 * the migration add_rls_policies_to_storage_tables: a private object is only
 * reachable by its owner (and the storage administrators) or through a
 * signed URL, through the API as well as in direct SQL under the
 * `authenticated` / `anon` roles. Rows are only written into a bucket that
 * takes the caller's writes (BucketWriteAccess*Test for the API side).
 *
 * Always booted in the RLS mode, whatever SUPABASE_STORAGE_RLS says.
 */
class StorageRowLevelSecurityTest extends StorageTestCase
{
    private const TABLES = ['storage_buckets', 'storage_objects', 'storage_resumable_uploads'];

    protected ?bool $storageRlsMode = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openBucket('private');
        $this->openBucket('assets', true);
        // Administrators' bucket: neither visible to nor writable by members.
        $this->bucket('vault');

        $this->actAs($this->owner);
        $this->rawUpload('private', 'secret.txt', 'owner secret', 'text/plain')->assertOk();
        $this->rawUpload('assets', 'logo.png', $this->png(), 'image/png')->assertOk();
    }

    public function test_rls_is_enabled_with_the_storage_policies(): void
    {
        foreach (self::TABLES as $table) {
            $row = DB::selectOne("select relrowsecurity, relforcerowsecurity from pg_class where oid = '{$table}'::regclass");
            $this->assertTrue($row->relrowsecurity, "RLS must be enabled on {$table}");
            $this->assertFalse($row->relforcerowsecurity, "{$table}: not forced, the owner (public and signed routes) keeps every row");
        }

        $policies = collect(DB::select("select tablename, policyname, cmd, roles from pg_policies where schemaname = 'public' and tablename like 'storage_%'"));

        $this->assertSame([
            'storage_buckets_delete_admin',
            'storage_buckets_insert_admin',
            'storage_buckets_select_member_uploads',
            'storage_buckets_select_owner_or_admin',
            'storage_buckets_select_public',
            'storage_buckets_service_role',
            'storage_buckets_update_admin',
            // storage_object_links: migration add_rls_policies_to_storage_object_links_table (StorageObjectLinksTest).
            'storage_object_links_delete_owner_or_admin',
            'storage_object_links_insert_owner_or_admin',
            'storage_object_links_select_owner_or_admin',
            'storage_object_links_service_role',
            'storage_object_links_update_owner_or_admin',
            'storage_objects_delete_owner_or_admin',
            'storage_objects_insert_owner',
            'storage_objects_select_owner_or_admin',
            'storage_objects_select_public_bucket',
            'storage_objects_service_role',
            'storage_objects_update_owner_or_admin',
            'storage_resumable_uploads_owner',
            'storage_resumable_uploads_service_role',
        ], $policies->pluck('policyname')->sort()->values()->all());

        // anon only gets the public read policies.
        $this->assertSame(
            ['storage_buckets_select_public', 'storage_objects_select_public_bucket'],
            $policies->filter(fn (object $policy): bool => str_contains((string) $policy->roles, 'anon'))->pluck('policyname')->sort()->values()->all(),
        );

        $this->assertTrue(DB::selectOne("select has_table_privilege('anon', 'storage_objects', 'select') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('anon', 'storage_objects', 'insert') as ok")->ok);
        $this->assertFalse(DB::selectOne("select has_table_privilege('anon', 'storage_resumable_uploads', 'select') as ok")->ok);
        $this->assertTrue(DB::selectOne("select has_table_privilege('authenticated', 'storage_objects', 'delete') as ok")->ok);
    }

    public function test_another_user_cannot_read_list_download_or_sign_a_private_object(): void
    {
        $this->actAs($this->other);

        $this->get('/storage/v1/object/private/secret.txt')->assertNotFound()->assertJsonPath('error', 'not_found');
        $this->get('/storage/v1/object/authenticated/private/secret.txt')->assertNotFound();
        $this->getJson('/storage/v1/object/info/private/secret.txt')->assertNotFound();
        $this->assertSame([], $this->postJson('/storage/v1/object/list/private')->assertOk()->json());
        $this->postJson('/storage/v1/object/sign/private/secret.txt', ['expiresIn' => 60])->assertNotFound();
        $this->postJson('/storage/v1/object/sign/private', ['expiresIn' => 60, 'paths' => ['secret.txt']])
            ->assertOk()
            ->assertJsonPath('0.signedURL', null);
        $this->postJson('/storage/v1/object/copy', ['bucketId' => 'private', 'sourceKey' => 'secret.txt', 'destinationKey' => 'stolen.txt'])->assertNotFound();
        $this->postJson('/storage/v1/object/move', ['bucketId' => 'private', 'sourceKey' => 'secret.txt', 'destinationKey' => 'stolen.txt'])->assertNotFound();
        $this->deleteJson('/storage/v1/object/private/secret.txt')->assertNotFound();
        $this->assertSame([], $this->deleteJson('/storage/v1/object/private', ['prefixes' => ['secret.txt']])->assertOk()->json());

        // Uploading their own file next to it does not reveal it either.
        $this->rawUpload('private', 'theirs.txt', 'theirs', 'text/plain')->assertOk();
        $this->assertSame(['theirs.txt'], array_column($this->postJson('/storage/v1/object/list/private')->assertOk()->json(), 'name'));

        $object = StorageObject::query()->where('name', 'secret.txt')->firstOrFail();
        $this->assertSame((string) $this->owner->id, $object->owner_id);
        $this->assertSame('owner secret', $this->disk()->get($object->diskKey()));

        // The owner and the storage administrators read it.
        $this->actAs($this->owner);
        $this->assertSame('owner secret', $this->get('/storage/v1/object/private/secret.txt')->assertOk()->streamedContent());
        $this->assertSame(['secret.txt'], array_column($this->postJson('/storage/v1/object/list/private')->assertOk()->json(), 'name'));

        $this->actAs($this->admin);
        $this->assertSame('owner secret', $this->get('/storage/v1/object/private/secret.txt')->assertOk()->streamedContent());
        $this->assertSame(['secret.txt', 'theirs.txt'], array_column($this->postJson('/storage/v1/object/list/private')->assertOk()->json(), 'name'));
    }

    public function test_another_user_reads_no_private_row_in_direct_sql(): void
    {
        $query = "select name from storage_objects where bucket_id = 'private' order by name";

        $this->assertSame([], $this->sqlAs($this->other, $query));
        $this->assertSame([], $this->sqlAs($this->other, "select name from storage_objects where name = 'secret.txt'"));
        $this->assertSame([0], $this->sqlAs($this->other, "select count(*)::int from storage_objects where bucket_id = 'private'"));
        $this->assertSame(['secret.txt'], $this->sqlAs($this->owner, $query));
        $this->assertSame(['secret.txt'], $this->sqlAs($this->admin, $query));

        // Objects of a public bucket are readable by every account.
        $this->assertSame(['logo.png'], $this->sqlAs($this->other, "select name from storage_objects where bucket_id = 'assets'"));

        // Buckets: the public ones for everybody, the ones open to member
        // uploads for every account, the others for their owner and the administrators.
        $this->assertSame(['assets', 'private'], $this->sqlAs($this->other, 'select id from storage_buckets order by id'));
        $this->assertSame(['assets', 'private', 'vault'], $this->sqlAs($this->admin, 'select id from storage_buckets order by id'));
        $this->assertSame(['assets'], $this->sqlAs(null, 'select id from storage_buckets order by id'));
    }

    public function test_direct_sql_writes_are_limited_to_the_owner(): void
    {
        $secret = StorageObject::query()->where('name', 'secret.txt')->firstOrFail();
        $logo = StorageObject::query()->where('name', 'logo.png')->firstOrFail();

        // Another account: rows of others are skipped, never written.
        $this->assertSame(0, $this->affectedAs($this->other, "update storage_objects set name = 'hijacked.txt' where id = ?", [$secret->id]));
        $this->assertSame(0, $this->affectedAs($this->other, 'update storage_objects set owner_id = ? where id = ?', [(string) $this->other->id, $logo->id]));
        $this->assertSame(0, $this->affectedAs($this->other, 'delete from storage_objects'));

        // Nobody creates a row in someone else's name.
        $forged = $this->failureAs($this->other, $this->insertSql(), ['private', 'forged.txt', (string) $this->owner->id]);
        $this->assertSame('42501', $forged?->errorInfo[0]);
        $this->assertStringContainsString('row-level security policy', (string) $forged?->getMessage());
        $this->assertSame(1, $this->affectedAs($this->other, $this->insertSql(), ['private', 'own.txt', (string) $this->other->id]));

        // The owner cannot hand an object over, nor point it at the bytes of another one.
        $this->assertSame('42501', $this->failureAs($this->owner, 'update storage_objects set owner_id = ? where id = ?', [(string) $this->other->id, $secret->id])?->errorInfo[0]);
        $this->assertSame('23505', $this->failureAs($this->owner, 'update storage_objects set version = ? where id = ?', [$logo->version, $secret->id])?->errorInfo[0]);
        $this->assertSame(1, $this->affectedAs($this->owner, "update storage_objects set user_metadata = '{\"tag\": 1}' where id = ?", [$secret->id]));

        // Rows only go into a bucket that takes the caller's writes: neither
        // into the administrators' bucket, nor into a public one closed to
        // member uploads, by insert or by moving an own object there.
        $this->bucket('brand', true);
        $this->assertSame('42501', $this->failureAs($this->other, $this->insertSql(), ['vault', 'mine.txt', (string) $this->other->id])?->errorInfo[0]);
        $this->assertSame('42501', $this->failureAs($this->other, $this->insertSql(), ['brand', 'mine.png', (string) $this->other->id])?->errorInfo[0]);
        $this->assertSame('42501', $this->failureAs($this->owner, "update storage_objects set bucket_id = 'brand' where id = ?", [$secret->id])?->errorInfo[0]);
        $this->assertSame(1, $this->affectedAs($this->admin, $this->insertSql(), ['brand', 'logo.png', (string) $this->admin->id]));

        // Buckets are administrated by the administrators only.
        $this->assertSame(0, $this->affectedAs($this->owner, 'update storage_buckets set "public" = true'));
        $this->assertSame('42501', $this->failureAs($this->owner, "insert into storage_buckets (id, name, \"public\") values ('mine', 'mine', true)")?->errorInfo[0]);
        $this->assertSame(1, $this->affectedAs($this->admin, "update storage_buckets set \"public\" = true where id = 'private'"));

        $fresh = StorageObject::query()->findOrFail($secret->id);
        $this->assertSame('secret.txt', $fresh->name);
        $this->assertSame((string) $this->owner->id, $fresh->owner_id);
        $this->assertSame($secret->version, $fresh->version);
        $this->assertSame((string) $this->owner->id, StorageObject::query()->findOrFail($logo->id)->owner_id);
    }

    public function test_a_signed_url_opens_a_private_object_to_anybody_holding_it(): void
    {
        $signed = '/storage/v1'.$this->postJson('/storage/v1/object/sign/private/secret.txt', ['expiresIn' => 60])->assertOk()->json('signedURL');

        $this->asGuest();
        $this->assertSame('owner secret', $this->get($signed)->assertOk()->streamedContent());

        $this->actAs($this->other);
        $this->assertSame('owner secret', $this->get($signed)->assertOk()->streamedContent());
        $this->get('/storage/v1/object/private/secret.txt')->assertNotFound();
    }

    public function test_a_public_bucket_is_readable_anonymously(): void
    {
        $this->asGuest();

        $this->assertSame($this->png(), $this->get('/storage/v1/object/public/assets/logo.png')->assertOk()->streamedContent());
        $this->getJson('/storage/v1/object/info/public/assets/logo.png')->assertOk()->assertJsonPath('name', 'logo.png');
        $this->get('/storage/v1/object/public/private/secret.txt')->assertNotFound();

        $this->assertSame(['logo.png'], $this->sqlAs(null, 'select name from storage_objects order by name'));
        $this->assertSame(['assets'], $this->sqlAs(null, 'select id from storage_buckets order by id'));
        $this->assertSame('42501', $this->failureAs(null, 'select count(*) from storage_resumable_uploads')?->errorInfo[0]);
    }

    public function test_another_user_cannot_overwrite_move_or_delete_a_public_object(): void
    {
        $logo = StorageObject::query()->where('name', 'logo.png')->firstOrFail();

        $this->actAs($this->other);
        $this->rawUpload('assets', 'logo.png', 'not a png', 'text/plain', ['x-upsert' => 'true'])->assertForbidden();
        $this->postJson('/storage/v1/object/move', ['bucketId' => 'assets', 'sourceKey' => 'logo.png', 'destinationKey' => 'mine.png'])->assertForbidden();
        $this->deleteJson('/storage/v1/object/assets/logo.png')->assertForbidden();
        $this->assertSame([], $this->deleteJson('/storage/v1/object/assets', ['prefixes' => ['logo.png']])->assertOk()->json());
        $this->postJson('/storage/v1/object/upload/sign/assets/logo.png', [], ['x-upsert' => 'true'])->assertForbidden();

        // Row and bytes are untouched (bytes only go with a row really deleted).
        $fresh = StorageObject::query()->findOrFail($logo->id);
        $this->assertSame([$logo->name, $logo->version, $logo->owner_id], [$fresh->name, $fresh->version, $fresh->owner_id]);
        $this->assertSame($this->png(), $this->disk()->get($logo->diskKey()));

        // A copy is theirs.
        $this->postJson('/storage/v1/object/copy', ['bucketId' => 'assets', 'sourceKey' => 'logo.png', 'destinationKey' => 'copy.png'])->assertOk();
        $this->assertSame((string) $this->other->id, StorageObject::query()->where('name', 'copy.png')->firstOrFail()->owner_id);

        // The owner overwrites, moves and deletes; the replaced bytes go after commit.
        $this->actAs($this->owner);
        $this->rawUpload('assets', 'logo.png', $this->png(10, 10), 'image/png', ['x-upsert' => 'true'])->assertOk();
        $this->assertFalse($this->disk()->exists($logo->diskKey()));
        $this->postJson('/storage/v1/object/move', ['bucketId' => 'assets', 'sourceKey' => 'logo.png', 'destinationKey' => 'brand/logo.png'])->assertOk();
        $this->deleteJson('/storage/v1/object/assets/brand/logo.png')->assertOk();
        $this->assertSame(['copy.png'], StorageObject::query()->where('bucket_id', 'assets')->pluck('name')->all());
    }

    public function test_a_resumable_upload_still_works_and_stays_private_to_its_owner(): void
    {
        $created = $this->createUpload('big/report.pdf', strlen(self::PDF))->assertCreated();
        $location = (string) parse_url((string) $created->headers->get('Location'), PHP_URL_PATH);

        // Another account neither sees nor feeds the upload.
        $this->actAs($this->other);
        $this->call('HEAD', $location, [], [], [], $this->server(['Tus-Resumable' => '1.0.0']))->assertNotFound();
        $this->sendChunk($location, 0, self::PDF)->assertNotFound();
        $this->assertSame([0], $this->sqlAs($this->other, 'select count(*)::int from storage_resumable_uploads'));
        $this->assertSame([1], $this->sqlAs($this->owner, 'select count(*)::int from storage_resumable_uploads'));

        $this->actAs($this->owner);
        $parts = str_split(self::PDF, 40);
        $offset = 0;

        foreach ($parts as $part) {
            $this->sendChunk($location, $offset, $part)->assertNoContent();
            $offset += strlen($part);
        }

        $object = StorageObject::query()->where('name', 'big/report.pdf')->firstOrFail();
        $this->assertSame((string) $this->owner->id, $object->owner_id);
        $this->assertSame(self::PDF, $this->disk()->get($object->diskKey()));
        $this->assertSame(0, ResumableUpload::query()->count());

        $this->actAs($this->other);
        $this->get('/storage/v1/object/private/big/report.pdf')->assertNotFound();
    }

    public function test_a_signed_upload_url_writes_as_its_signer(): void
    {
        $token = $this->postJson('/storage/v1/object/upload/sign/private/signed.txt')->assertOk()->json('token');

        $this->asGuest();
        $this->call('PUT', '/storage/v1/object/upload/sign/private/signed.txt?token='.$token, [], [], [], $this->server([
            'Content-Type' => 'text/plain',
            'Accept' => 'application/json',
        ]), 'uploaded by url')->assertOk();

        $object = StorageObject::query()->where('name', 'signed.txt')->firstOrFail();
        $this->assertSame((string) $this->owner->id, $object->owner_id);

        // Another account cannot mint an overwrite URL for the owner's object.
        $this->actAs($this->other);
        $this->postJson('/storage/v1/object/upload/sign/private/signed.txt', [], ['x-upsert' => 'true'])->assertForbidden();
    }

    public function test_a_bucket_specific_policy_narrows_uploads(): void
    {
        $this->openBucket('avatars', true);

        // Supabase's "one folder per user" rule, added as a RESTRICTIVE
        // policy for one bucket (rolled back with the test transaction).
        DB::unprepared(<<<'SQL'
            create policy storage_objects_avatars_own_folder on storage_objects as restrictive
            for insert to authenticated
            with check (bucket_id <> 'avatars' or split_part(name, '/', 1) = (select auth.uid())::text)
            SQL);

        $this->rawUpload('avatars', "{$this->other->id}/me.png", $this->png(), 'image/png')
            ->assertForbidden()
            ->assertJsonPath('error', 'unauthorized');
        $this->rawUpload('avatars', "{$this->owner->id}/me.png", $this->png(), 'image/png')->assertOk();
        $this->rawUpload('private', 'anywhere.txt', 'elsewhere', 'text/plain')->assertOk();

        $this->assertSame(["{$this->owner->id}/me.png"], StorageObject::query()->where('bucket_id', 'avatars')->pluck('name')->all());
    }

    public function test_the_rls_mode_fails_closed_without_a_role_context(): void
    {
        // The rls middleware turned into a pass-through: the queries would run
        // as the table owner and see every row, so the authorizer refuses all.
        config(['rls.enabled' => false, 'app.debug' => false]);
        Log::spy();

        $this->get('/storage/v1/object/private/secret.txt')->assertNotFound();
        $this->postJson('/storage/v1/object/list/private')->assertNotFound();
        $this->rawUpload('private', 'new.txt', 'new', 'text/plain')->assertNotFound();
        $this->assertDatabaseMissing('storage_objects', ['name' => 'new.txt']);

        // ... and says why in the log.
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, 'RLS_ENABLED') && str_contains($message, 'SUPABASE_STORAGE_RLS'))
            ->atLeast()->once();

        // Public and signed URLs do not depend on it.
        $this->asGuest();
        $this->get('/storage/v1/object/public/assets/logo.png')->assertOk();
    }

    public function test_the_missing_role_context_is_an_explicit_error_in_debug(): void
    {
        config(['rls.enabled' => false, 'app.debug' => true]);

        $this->getJson('/storage/v1/object/info/private/secret.txt')
            ->assertStatus(500)
            ->assertJsonPath('exception', MissingRoleContextException::class)
            ->assertJsonPath('message', MissingRoleContextException::make()->getMessage());

        config(['rls.enabled' => true]);
        $this->getJson('/storage/v1/object/info/private/secret.txt')->assertOk();
    }

    public function test_the_role_context_is_read_once_per_transaction(): void
    {
        foreach (range(1, 5) as $index) {
            $this->rawUpload('private', "bulk/{$index}.txt", "bulk {$index}", 'text/plain')->assertOk();
        }

        $checks = 0;
        DB::listen(function (QueryExecuted $query) use (&$checks): void {
            if (str_contains($query->sql, 'current_user <> session_user')) {
                $checks++;
            }
        });

        $names = array_map(static fn (int $index): string => "bulk/{$index}.txt", range(1, 5));
        $this->deleteJson('/storage/v1/object/private', ['prefixes' => $names])->assertOk()->assertJsonCount(5);

        // Once for the request transaction, not once per object (3N before).
        $this->assertSame(1, $checks);
        $this->assertSame(0, StorageObject::query()->where('name', 'like', 'bulk/%')->count());
    }

    public function test_the_migration_guards_the_table_owner_and_is_reversible(): void
    {
        $migration = $this->migration();

        $migration->down();

        $this->assertSame(0, DB::table('pg_policies')->where('schemaname', 'public')->whereIn('tablename', self::TABLES)->count());
        foreach (self::TABLES as $table) {
            $this->assertFalse(DB::selectOne("select relrowsecurity from pg_class where oid = '{$table}'::regclass")->relrowsecurity);
            $this->assertFalse(DB::selectOne("select has_table_privilege('authenticated', '{$table}', 'select') as ok")->ok, "{$table}: deny by default again");
            $this->assertFalse(DB::selectOne("select has_table_privilege('anon', '{$table}', 'select') as ok")->ok);
        }
        $this->assertSame(0, DB::table('pg_indexes')->where('indexname', 'storage_objects_version_unique')->count());

        $migration->up();

        $this->assertSame(15, DB::table('pg_policies')->where('schemaname', 'public')->whereIn('tablename', self::TABLES)->count());
        $this->assertSame(1, DB::table('pg_indexes')->where('indexname', 'storage_objects_version_unique')->count());

        // A connection role that neither owns the tables nor bypasses RLS is refused before any DDL.
        DB::unprepared(<<<'SQL'
            create role storage_rls_test_owner nologin nosuperuser nobypassrls;
            grant usage on schema public to storage_rls_test_owner;
            SQL);
        DB::unprepared('set local role storage_rls_test_owner');

        try {
            $migration->up();
            $this->fail('RuntimeException expected');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('owned by role', $exception->getMessage());
            $this->assertStringContainsString('"storage_rls_test_owner"', $exception->getMessage());
            $this->assertStringContainsString('bypassrls', $exception->getMessage());
        } finally {
            DB::unprepared('reset role');
        }
    }

    private function migration(): Migration
    {
        $migration = require base_path('database/migrations/2026_10_16_110000_add_rls_policies_to_storage_tables.php');
        $this->assertInstanceOf(Migration::class, $migration);

        return $migration;
    }

    private function insertSql(): string
    {
        return 'insert into storage_objects (id, bucket_id, name, owner_id, version) values (gen_random_uuid(), ?, ?, ?, gen_random_uuid())';
    }

    /**
     * One statement the way an external SQL client would run it: BEGIN,
     * SET LOCAL ROLE authenticated (anon without user), the claims GUC.
     *
     * @param  list<mixed>  $bindings
     * @return list<mixed> first column of every row
     */
    private function sqlAs(?User $user, string $sql, array $bindings = []): array
    {
        return $this->asRole($user, fn (): array => array_map(
            static fn (object $row): mixed => array_values((array) $row)[0],
            DB::select($sql, $bindings),
        ));
    }

    /**
     * @param  list<mixed>  $bindings
     */
    private function affectedAs(?User $user, string $sql, array $bindings = []): int
    {
        return $this->asRole($user, fn (): int => DB::affectingStatement($sql, $bindings));
    }

    /**
     * Database error of the statement, or null when it succeeded. A failing
     * statement aborts the savepoint, which also undoes SET LOCAL ROLE.
     *
     * @param  list<mixed>  $bindings
     */
    private function failureAs(?User $user, string $sql, array $bindings = []): ?QueryException
    {
        try {
            $this->asRole($user, fn (): bool => DB::statement($sql, $bindings));
        } catch (QueryException $exception) {
            return $exception;
        }

        return null;
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    private function asRole(?User $user, \Closure $callback): mixed
    {
        $claims = $user === null
            ? ['role' => 'anon']
            : ['sub' => (string) $user->id, 'role' => 'authenticated', 'app_metadata' => ['roles' => $user->getRoleNames()->values()->all()]];

        return DB::transaction(function () use ($user, $claims, $callback): mixed {
            DB::unprepared('set local role '.($user === null ? 'anon' : 'authenticated'));
            DB::select('select set_config(?, ?, true)', [RlsManager::CLAIMS_SETTING, json_encode($claims, JSON_THROW_ON_ERROR)]);

            // On failure the savepoint rollback undoes both settings.
            $result = $callback();

            DB::unprepared('reset role');
            DB::select('select set_config(?, ?, true)', [RlsManager::CLAIMS_SETTING, '']);

            return $result;
        });
    }

    private function createUpload(string $name, int $length): TestResponse
    {
        $metadata = implode(',', [
            'bucketName '.base64_encode('private'),
            'objectName '.base64_encode($name),
            'contentType '.base64_encode('application/pdf'),
        ]);

        return $this->call('POST', '/storage/v1/upload/resumable', [], [], [], $this->server([
            'Tus-Resumable' => '1.0.0',
            'Upload-Length' => (string) $length,
            'Upload-Metadata' => $metadata,
            'Accept' => 'application/json',
        ]));
    }

    private function sendChunk(string $location, int $offset, string $chunk): TestResponse
    {
        return $this->call('PATCH', $location, [], [], [], $this->server([
            'Tus-Resumable' => '1.0.0',
            'Upload-Offset' => (string) $offset,
            'Content-Type' => 'application/offset+octet-stream',
            'Accept' => 'application/json',
        ]), $chunk);
    }
}
