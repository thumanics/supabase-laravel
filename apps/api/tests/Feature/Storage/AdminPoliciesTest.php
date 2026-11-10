<?php

namespace Tests\Feature\Storage;

/**
 * GET /storage/v1/admin/policies: the read-only RLS catalog of the storage
 * tables, for the Studio file explorer. Administrators only, read under
 * their own role.
 */
class AdminPoliciesTest extends StorageTestCase
{
    public function test_an_admin_reads_the_rls_state_and_policies_of_the_storage_tables(): void
    {
        $response = $this->actAs($this->admin)->getJson('/storage/v1/admin/policies')->assertOk();

        $tables = array_column($response->json('tables'), null, 'name');
        $this->assertArrayHasKey('storage_buckets', $tables);
        $this->assertArrayHasKey('storage_objects', $tables);
        $this->assertTrue($tables['storage_objects']['rls_enabled']);
        $this->assertFalse($tables['storage_objects']['rls_forced']);

        $policies = collect($response->json('policies'));
        $this->assertTrue($policies->contains('name', 'storage_objects_select_owner_or_admin'));

        $insert = $policies->firstWhere('name', 'storage_objects_insert_owner');
        $this->assertIsArray($insert);
        $this->assertSame('storage_objects', $insert['table']);
        $this->assertSame('insert', $insert['command']);
        $this->assertTrue($insert['permissive']);
        $this->assertSame(['authenticated'], $insert['roles']);
        $this->assertNull($insert['using']);
        $this->assertStringContainsString('auth.uid()', (string) $insert['with_check']);

        $select = $policies->firstWhere('name', 'storage_buckets_select_public');
        $this->assertIsArray($select);
        $this->assertSame(['anon', 'authenticated'], $select['roles']);
        $this->assertStringContainsString('public', (string) $select['using']);

        // Every policy belongs to a storage table.
        $this->assertSame([], $policies->pluck('table')->unique()->diff(array_keys($tables))->values()->all());
    }

    public function test_a_regular_user_gets_403(): void
    {
        $this->actAs($this->owner)
            ->getJson('/storage/v1/admin/policies')
            ->assertForbidden()
            ->assertJsonPath('statusCode', '403')
            ->assertJsonPath('error', 'unauthorized');
    }

    public function test_guests_get_401(): void
    {
        $this->asGuest()->getJson('/storage/v1/admin/policies')->assertUnauthorized();
    }

    public function test_listing_returns_the_owner_of_each_object_and_none_for_folders(): void
    {
        $this->bucket('docs');
        $this->actAs($this->admin);
        $this->rawUpload('docs', 'reports/q1.txt', 'q1', 'text/plain')->assertOk();
        $this->rawUpload('docs', 'readme.txt', 'hi', 'text/plain')->assertOk();

        $rows = collect($this->postJson('/storage/v1/object/list/docs')->assertOk()->json())->keyBy('name');

        $this->assertNull($rows['reports']['owner']);
        $this->assertSame((string) $this->admin->id, $rows['readme.txt']['owner']);
    }

    public function test_listing_hides_the_owner_of_other_users_objects_from_a_regular_user(): void
    {
        $this->bucket('gallery', true, ['allow_member_uploads' => true]);
        $this->actAs($this->owner);
        $this->rawUpload('gallery', 'mine.txt', 'a', 'text/plain')->assertOk();
        $this->actAs($this->other);
        $this->rawUpload('gallery', 'theirs.txt', 'b', 'text/plain')->assertOk();

        $rows = collect($this->postJson('/storage/v1/object/list/gallery')->assertOk()->json())->keyBy('name');
        $this->assertSame((string) $this->other->id, $rows['theirs.txt']['owner']);
        $this->assertNull($rows['mine.txt']['owner']);

        $this->actAs($this->admin);
        $rows = collect($this->postJson('/storage/v1/object/list/gallery')->assertOk()->json())->keyBy('name');
        $this->assertSame((string) $this->owner->id, $rows['mine.txt']['owner']);
    }
}
