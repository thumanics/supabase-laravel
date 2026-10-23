<?php

namespace Tests\Feature\Storage;

use SupabaseLaravel\Storage\Exceptions\StorageException;
use SupabaseLaravel\Storage\Support\PathGuard;

/**
 * Object names never escape their bucket: traversal segments, absolute
 * paths, backslashes and control characters are refused before any write.
 */
class PathTraversalTest extends StorageTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->openBucket('docs');
        $this->actAs($this->owner);
    }

    public function test_traversal_names_are_refused_on_upload(): void
    {
        foreach (['..%2Fescape.txt', 'a%2F..%2F..%2Fescape.txt', '%2E%2E/escape.txt', 'a/./b.txt', 'a//b.txt', 'a%5C..%5Cb.txt', 'a%00b.txt'] as $path) {
            $this->rawUpload('docs', $path, 'x', 'text/plain')
                ->assertStatus(400, "path {$path} must be refused")
                ->assertJsonPath('error', 'invalid_key');
        }

        $this->assertDatabaseCount('storage_objects', 0);
        $this->assertSame([], $this->disk()->allFiles());
    }

    public function test_traversal_is_refused_on_move_copy_list_and_sign(): void
    {
        $this->rawUpload('docs', 'a.txt', 'x', 'text/plain')->assertOk();

        $this->postJson('/storage/v1/object/move', ['bucketId' => 'docs', 'sourceKey' => 'a.txt', 'destinationKey' => '../b.txt'])->assertStatus(400);
        $this->postJson('/storage/v1/object/copy', ['bucketId' => 'docs', 'sourceKey' => 'a.txt', 'destinationKey' => '/etc/passwd'])->assertStatus(400);
        $this->postJson('/storage/v1/object/copy', ['bucketId' => '../docs', 'sourceKey' => 'a.txt', 'destinationKey' => 'b.txt'])->assertStatus(400);
        $this->postJson('/storage/v1/object/list/docs', ['prefix' => '../'])->assertStatus(400);
        $this->postJson('/storage/v1/object/sign/docs', ['expiresIn' => 60, 'paths' => ['../a.txt']])->assertOk()->assertJsonPath('0.signedURL', null);
        $this->postJson('/storage/v1/object/list/docs', ['prefix' => '%'])->assertOk()->assertExactJson([]);

        $this->assertDatabaseCount('storage_objects', 1);
    }

    public function test_the_guard_accepts_regular_names(): void
    {
        $this->assertSame('photos/2026/été 1.jpg', PathGuard::objectName('photos/2026/été 1.jpg'));
        $this->assertSame('docs/', PathGuard::prefix('docs'));
        $this->assertSame('', PathGuard::prefix(null));

        foreach (['a/../b', 'folder/', '/etc/passwd', 'a\\b', "a\0b", ' /x', ''] as $name) {
            try {
                PathGuard::objectName($name);
                $this->fail("{$name} must be refused");
            } catch (StorageException $e) {
                $this->assertSame(400, $e->status);
            }
        }
    }
}
