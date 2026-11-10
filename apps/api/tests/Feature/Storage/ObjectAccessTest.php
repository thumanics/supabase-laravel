<?php

namespace Tests\Feature\Storage;

use SupabaseLaravel\Storage\Models\StorageObject;

/**
 * Owner vs other user vs admin, public vs private buckets, listing, bulk
 * delete, move and copy.
 */
class ObjectAccessTest extends StorageTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->openBucket('private');
        $this->openBucket('assets', true);

        $this->actAs($this->owner);
        $this->rawUpload('private', 'secret.txt', 'owner secret', 'text/plain')->assertOk();
        $this->rawUpload('assets', 'logo.png', $this->png(), 'image/png')->assertOk();
    }

    public function test_only_the_owner_and_admins_read_a_private_object(): void
    {
        $this->assertSame('owner secret', $this->get('/storage/v1/object/private/secret.txt')->assertOk()->streamedContent());

        $this->actAs($this->other);
        $this->get('/storage/v1/object/private/secret.txt')->assertNotFound()->assertJsonPath('error', 'not_found');
        $this->getJson('/storage/v1/object/info/private/secret.txt')->assertNotFound();
        $this->postJson('/storage/v1/object/sign/private/secret.txt', ['expiresIn' => 60])->assertNotFound();

        $this->actAs($this->admin);
        $this->assertSame('owner secret', $this->get('/storage/v1/object/private/secret.txt')->assertOk()->streamedContent());

        $this->asGuest();
        $this->get('/storage/v1/object/public/private/secret.txt')->assertNotFound();
    }

    public function test_public_bucket_objects_are_readable_without_authentication(): void
    {
        $this->asGuest();

        $response = $this->get('/storage/v1/object/public/assets/logo.png')->assertOk();
        $response->assertHeader('Content-Type', 'image/png');
        $this->assertStringContainsString('public', (string) $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertSame($this->png(), $response->streamedContent());

        $this->getJson('/storage/v1/object/info/public/assets/logo.png')->assertOk()->assertJsonPath('name', 'logo.png');

        $this->actAs($this->other);
        $this->get('/storage/v1/object/assets/logo.png')->assertOk();
    }

    public function test_only_the_owner_and_admins_delete(): void
    {
        $this->actAs($this->other);
        $this->deleteJson('/storage/v1/object/private/secret.txt')->assertNotFound();
        $this->deleteJson('/storage/v1/object/assets/logo.png')->assertForbidden();
        $this->deleteJson('/storage/v1/object/assets', ['prefixes' => ['logo.png']])->assertOk()->assertExactJson([]);
        $this->assertDatabaseCount('storage_objects', 2);

        $this->actAs($this->owner);
        $this->deleteJson('/storage/v1/object/private/secret.txt')->assertOk();

        $this->actAs($this->admin);
        $this->deleteJson('/storage/v1/object/assets', ['prefixes' => ['logo.png', 'missing.png']])
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.name', 'logo.png');

        $this->assertDatabaseCount('storage_objects', 0);
        $this->assertSame([], $this->disk()->allFiles());
    }

    public function test_bulk_delete_only_removes_what_the_user_owns(): void
    {
        $this->actAs($this->other);
        $this->rawUpload('private', 'theirs.txt', 'other', 'text/plain')->assertOk();

        $this->deleteJson('/storage/v1/object/private', ['prefixes' => ['theirs.txt', 'secret.txt']])
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.name', 'theirs.txt');

        $this->assertDatabaseHas('storage_objects', ['name' => 'secret.txt']);
    }

    public function test_listing_returns_one_folder_level_with_paging_and_sorting(): void
    {
        foreach (['docs/a.txt', 'docs/b.txt', 'docs/sub/c.txt', 'docs/sub/deeper/d.txt', 'root.txt'] as $name) {
            $this->rawUpload('private', $name, $name, 'text/plain')->assertOk();
        }

        $root = $this->postJson('/storage/v1/object/list/private', ['prefix' => ''])->assertOk()->json();
        $this->assertSame(['docs', 'root.txt', 'secret.txt'], array_column($root, 'name'));
        $this->assertNull($root[0]['id']);
        $this->assertNotNull($root[1]['id']);
        $this->assertSame(strlen('root.txt'), $root[1]['metadata']['size']);

        $docs = $this->postJson('/storage/v1/object/list/private', ['prefix' => 'docs'])->assertOk()->json();
        $this->assertSame(['a.txt', 'b.txt', 'sub'], array_column($docs, 'name'));

        $page = $this->postJson('/storage/v1/object/list/private', [
            'prefix' => 'docs/',
            'limit' => 2,
            'offset' => 1,
            'sortBy' => ['column' => 'name', 'order' => 'desc'],
        ])->assertOk()->json();
        $this->assertSame(['b.txt', 'a.txt'], array_column($page, 'name'));

        $search = $this->postJson('/storage/v1/object/list/private', ['prefix' => 'docs', 'search' => 'b'])->assertOk()->json();
        $this->assertSame(['b.txt'], array_column($search, 'name'));

        $this->postJson('/storage/v1/object/list/private', ['sortBy' => ['column' => 'owner_id; drop table x']])->assertStatus(400);
    }

    public function test_listing_a_private_bucket_only_shows_the_users_objects(): void
    {
        $this->actAs($this->other);
        $this->rawUpload('private', 'theirs.txt', 'other', 'text/plain')->assertOk();

        $this->assertSame(['theirs.txt'], array_column($this->postJson('/storage/v1/object/list/private')->assertOk()->json(), 'name'));

        $this->actAs($this->admin);
        $this->assertSame(['secret.txt', 'theirs.txt'], array_column($this->postJson('/storage/v1/object/list/private')->assertOk()->json(), 'name'));

        $this->actAs($this->other);
        $this->assertSame(['logo.png'], array_column($this->postJson('/storage/v1/object/list/assets')->assertOk()->json(), 'name'));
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

    public function test_guests_cannot_list_even_a_public_bucket_so_no_owner_reaches_them(): void
    {
        $this->asGuest()->postJson('/storage/v1/object/list/assets')->assertUnauthorized();
    }

    public function test_move_renames_without_touching_the_bytes(): void
    {
        $key = StorageObject::query()->where('name', 'secret.txt')->firstOrFail()->diskKey();

        $this->postJson('/storage/v1/object/move', ['bucketId' => 'private', 'sourceKey' => 'secret.txt', 'destinationKey' => 'archive/secret.txt'])
            ->assertOk()
            ->assertExactJson(['message' => 'Successfully moved']);

        $moved = StorageObject::query()->where('name', 'archive/secret.txt')->firstOrFail();
        $this->assertSame($key, $moved->diskKey());
        $this->assertSame('owner secret', $this->get('/storage/v1/object/private/archive/secret.txt')->streamedContent());

        $this->rawUpload('private', 'other.txt', 'x', 'text/plain')->assertOk();
        $this->postJson('/storage/v1/object/move', ['bucketId' => 'private', 'sourceKey' => 'other.txt', 'destinationKey' => 'archive/secret.txt'])
            ->assertStatus(409);

        $this->actAs($this->other);
        $this->postJson('/storage/v1/object/move', ['bucketId' => 'assets', 'sourceKey' => 'logo.png', 'destinationKey' => 'stolen.png'])
            ->assertForbidden();
    }

    public function test_copy_creates_an_independent_object_owned_by_the_caller(): void
    {
        $this->actAs($this->other);
        $this->postJson('/storage/v1/object/copy', ['bucketId' => 'assets', 'sourceKey' => 'logo.png', 'destinationKey' => 'mine.png', 'destinationBucket' => 'private'])
            ->assertOk()
            ->assertJsonPath('Key', 'private/mine.png');

        $copy = StorageObject::query()->where('name', 'mine.png')->firstOrFail();
        $original = StorageObject::query()->where('name', 'logo.png')->firstOrFail();
        $this->assertSame((string) $this->other->id, $copy->owner_id);
        $this->assertNotSame($original->diskKey(), $copy->diskKey());
        $this->assertSame($this->disk()->get($original->diskKey()), $this->disk()->get($copy->diskKey()));

        $this->postJson('/storage/v1/object/copy', ['bucketId' => 'private', 'sourceKey' => 'secret.txt', 'destinationKey' => 'leak.txt'])
            ->assertNotFound();
    }

    public function test_copy_respects_the_destination_bucket_rules(): void
    {
        $this->openBucket('pdf-only', false, ['allowed_mime_types' => ['application/pdf']]);

        $this->postJson('/storage/v1/object/copy', ['bucketId' => 'private', 'sourceKey' => 'secret.txt', 'destinationKey' => 'x.txt', 'destinationBucket' => 'pdf-only'])
            ->assertStatus(415);
    }
}
