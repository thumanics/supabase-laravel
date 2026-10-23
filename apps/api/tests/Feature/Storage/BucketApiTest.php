<?php

namespace Tests\Feature\Storage;

use SupabaseLaravel\Storage\Models\Bucket;

/**
 * /storage/v1/bucket: admin-only writes, visibility of private buckets.
 */
class BucketApiTest extends StorageTestCase
{
    public function test_an_admin_creates_a_bucket_with_limits(): void
    {
        $this->actAs($this->admin)
            ->postJson('/storage/v1/bucket', [
                'name' => 'avatars',
                'public' => true,
                'file_size_limit' => '1MB',
                'allowed_mime_types' => ['image/png', 'image/*'],
            ])
            ->assertOk()
            ->assertExactJson(['name' => 'avatars']);

        $bucket = Bucket::query()->findOrFail('avatars');
        $this->assertTrue($bucket->public);
        $this->assertSame(1024 * 1024, $bucket->file_size_limit);
        $this->assertSame(['image/png', 'image/*'], $bucket->allowed_mime_types);
        $this->assertSame((string) $this->admin->id, $bucket->owner_id);

        $this->getJson('/storage/v1/bucket/avatars')
            ->assertOk()
            ->assertJsonPath('id', 'avatars')
            ->assertJsonPath('public', true)
            ->assertJsonPath('file_size_limit', 1048576);
    }

    public function test_a_regular_user_cannot_manage_buckets(): void
    {
        $this->bucket('docs');

        $this->actAs($this->owner)
            ->postJson('/storage/v1/bucket', ['name' => 'mine'])
            ->assertForbidden()
            ->assertJsonPath('statusCode', '403')
            ->assertJsonPath('error', 'unauthorized');

        $this->putJson('/storage/v1/bucket/docs', ['public' => true])->assertForbidden();
        $this->postJson('/storage/v1/bucket/docs/empty')->assertForbidden();
        $this->deleteJson('/storage/v1/bucket/docs')->assertForbidden();

        $this->assertDatabaseMissing('storage_buckets', ['id' => 'mine']);
        $this->assertFalse(Bucket::query()->findOrFail('docs')->public);
    }

    public function test_guests_get_401(): void
    {
        $this->asGuest()->getJson('/storage/v1/bucket')->assertUnauthorized();
        $this->postJson('/storage/v1/bucket', ['name' => 'x'])->assertUnauthorized();
    }

    public function test_users_only_see_public_buckets_and_admins_see_all(): void
    {
        $this->bucket('public-assets', true);
        $this->bucket('private-docs');

        $this->actAs($this->owner)
            ->getJson('/storage/v1/bucket')
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.id', 'public-assets');

        $this->getJson('/storage/v1/bucket/private-docs')->assertNotFound()->assertJsonPath('error', 'bucket_not_found');

        $this->actAs($this->admin)
            ->getJson('/storage/v1/bucket')
            ->assertOk()
            ->assertJsonCount(2);
    }

    public function test_bucket_names_are_validated_and_unique(): void
    {
        $this->actAs($this->admin);

        $this->postJson('/storage/v1/bucket', ['name' => '../etc'])->assertStatus(400)->assertJsonPath('error', 'invalid_request');
        $this->postJson('/storage/v1/bucket', ['name' => 'public'])->assertStatus(400);
        $this->postJson('/storage/v1/bucket', ['name' => 'docs', 'file_size_limit' => 'lots'])->assertStatus(400);
        $this->postJson('/storage/v1/bucket', ['name' => 'docs', 'allowed_mime_types' => ['not a mime']])->assertStatus(400);

        $this->postJson('/storage/v1/bucket', ['name' => 'docs'])->assertOk();
        $this->postJson('/storage/v1/bucket', ['name' => 'docs'])->assertStatus(409)->assertJsonPath('error', 'duplicate');
    }

    public function test_admin_updates_empties_and_deletes_a_bucket(): void
    {
        $this->openBucket('docs');

        $this->actAs($this->owner);
        $this->rawUpload('docs', 'a.pdf', self::PDF)->assertOk();

        $this->actAs($this->admin);
        $this->putJson('/storage/v1/bucket/docs', ['public' => true, 'file_size_limit' => 2048, 'allowed_mime_types' => ['application/pdf']])
            ->assertOk()
            ->assertExactJson(['message' => 'Successfully updated']);

        $bucket = Bucket::query()->findOrFail('docs');
        $this->assertTrue($bucket->public);
        $this->assertSame(2048, $bucket->file_size_limit);

        $this->deleteJson('/storage/v1/bucket/docs')->assertStatus(409);

        $this->postJson('/storage/v1/bucket/docs/empty')->assertOk();
        $this->assertDatabaseCount('storage_objects', 0);
        $this->assertSame([], $this->disk()->allFiles());

        $this->deleteJson('/storage/v1/bucket/docs')->assertOk()->assertExactJson(['message' => 'Successfully deleted']);
        $this->assertDatabaseMissing('storage_buckets', ['id' => 'docs']);
    }
}
