<?php

namespace Tests\Feature\Storage;

use SupabaseLaravel\Storage\Models\StorageObject;

/**
 * Upload / download / limits / upsert on /storage/v1/object.
 */
class ObjectApiTest extends StorageTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->openBucket('docs');
        $this->actAs($this->owner);
    }

    public function test_a_raw_upload_is_stored_and_streamed_back(): void
    {
        $this->rawUpload('docs', 'reports/2026/q1.pdf', self::PDF, 'application/pdf')
            ->assertOk()
            ->assertJsonPath('Key', 'docs/reports/2026/q1.pdf')
            ->assertJsonStructure(['Id', 'Key']);

        $object = StorageObject::query()->where('name', 'reports/2026/q1.pdf')->firstOrFail();
        $this->assertSame((string) $this->owner->id, $object->owner_id);
        $this->assertSame('application/pdf', $object->metadata['mimetype']);
        $this->assertSame(strlen(self::PDF), $object->metadata['size']);
        $this->assertSame('"'.md5(self::PDF).'"', $object->metadata['eTag']);
        $this->assertStringStartsWith('objects/', $object->diskKey());
        $this->assertSame(self::PDF, $this->disk()->get($object->diskKey()));

        $response = $this->get('/storage/v1/object/docs/reports/2026/q1.pdf')->assertOk();
        $this->assertSame(self::PDF, $response->streamedContent());
        $response->assertHeader('Content-Type', 'application/pdf');
        $response->assertHeader('ETag', '"'.md5(self::PDF).'"');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('max-age=3600', (string) $response->headers->get('Cache-Control'));

        $this->get('/storage/v1/object/authenticated/docs/reports/2026/q1.pdf')->assertOk();

        $this->withHeaders(['If-None-Match' => '"'.md5(self::PDF).'"'])
            ->get('/storage/v1/object/docs/reports/2026/q1.pdf')
            ->assertStatus(304);
    }

    public function test_a_multipart_upload_keeps_cache_control_and_sniffs_the_type(): void
    {
        $this->multipartUpload('docs', 'scan.pdf', self::PDF, 'scan.png')->assertOk();

        $object = StorageObject::query()->where('name', 'scan.pdf')->firstOrFail();
        $this->assertSame('application/pdf', $object->metadata['mimetype']);
        $this->assertSame('max-age=120', $object->metadata['cacheControl']);

        $this->getJson('/storage/v1/object/info/docs/scan.pdf')
            ->assertOk()
            ->assertJsonPath('name', 'scan.pdf')
            ->assertJsonPath('bucket_id', 'docs')
            ->assertJsonPath('metadata.size', strlen(self::PDF));

        $this->get('/storage/v1/object/docs/scan.pdf?download=my-scan.pdf')
            ->assertOk()
            ->assertHeader('Content-Disposition', 'attachment; filename=my-scan.pdf');
    }

    public function test_the_bucket_size_limit_is_enforced(): void
    {
        $this->openBucket('small', false, ['file_size_limit' => 10]);

        $this->rawUpload('small', 'big.txt', str_repeat('a', 11), 'text/plain')
            ->assertStatus(413)
            ->assertJsonPath('error', 'payload_too_large');

        $this->multipartUpload('small', 'big.txt', str_repeat('a', 11))->assertStatus(413);

        $this->rawUpload('small', 'ok.txt', str_repeat('a', 10), 'text/plain')->assertOk();
        $this->assertDatabaseMissing('storage_objects', ['name' => 'big.txt']);
    }

    public function test_the_global_size_limit_caps_bucket_limits(): void
    {
        config(['supabase-storage.max_file_size' => 5]);

        $this->rawUpload('docs', 'big.txt', 'abcdef', 'text/plain')->assertStatus(413);
    }

    public function test_allowed_mime_types_use_the_real_content_type(): void
    {
        $this->openBucket('images', false, ['allowed_mime_types' => ['image/*']]);

        $this->rawUpload('images', 'photo.png', self::PDF, 'image/png')
            ->assertStatus(415)
            ->assertJsonPath('error', 'invalid_mime_type');

        $this->multipartUpload('images', 'photo.png', 'plain text', 'photo.png')->assertStatus(415);

        $this->rawUpload('images', 'photo.png', $this->png(), 'application/octet-stream')->assertOk();
        $this->assertSame('image/png', StorageObject::query()->where('name', 'photo.png')->firstOrFail()->mimeType());
    }

    public function test_executable_content_is_refused_in_every_bucket(): void
    {
        $this->rawUpload('docs', 'page.txt', '<!DOCTYPE html><html><body><script>alert(1)</script></body></html>', 'text/plain')
            ->assertStatus(415);

        $this->rawUpload('docs', 'logo.svg', '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'image/svg+xml')
            ->assertStatus(415);

        $this->assertDatabaseCount('storage_objects', 0);
        $this->assertSame([], $this->disk()->allFiles());
    }

    public function test_a_declared_text_subtype_refines_text_plain(): void
    {
        $this->rawUpload('docs', 'data.csv', "a,b\n1,2\n", 'text/csv')->assertOk();

        $this->assertSame('text/csv', StorageObject::query()->where('name', 'data.csv')->firstOrFail()->mimeType());
    }

    public function test_upsert_behaviour(): void
    {
        $this->rawUpload('docs', 'note.txt', 'first', 'text/plain')->assertOk();
        $firstKey = StorageObject::query()->where('name', 'note.txt')->firstOrFail()->diskKey();

        $this->rawUpload('docs', 'note.txt', 'second', 'text/plain')
            ->assertStatus(409)
            ->assertJsonPath('error', 'duplicate');

        $this->rawUpload('docs', 'note.txt', 'second', 'text/plain', ['x-upsert' => 'true'])->assertOk();

        $object = StorageObject::query()->where('name', 'note.txt')->firstOrFail();
        $this->assertSame('second', $this->disk()->get($object->diskKey()));
        $this->assertFalse($this->disk()->exists($firstKey), 'the previous version is removed');
        $this->assertSame(1, StorageObject::query()->count());

        $this->rawUpload('docs', 'note.txt', 'third', 'text/plain', [], 'PUT')->assertOk();
        $this->assertSame('third', $this->disk()->get($object->fresh()->diskKey()));

        $this->rawUpload('docs', 'missing.txt', 'x', 'text/plain', [], 'PUT')->assertNotFound();
    }

    public function test_another_user_cannot_overwrite_with_upsert(): void
    {
        $this->rawUpload('docs', 'note.txt', 'mine', 'text/plain')->assertOk();

        $this->actAs($this->other);
        $this->rawUpload('docs', 'note.txt', 'theirs', 'text/plain', ['x-upsert' => 'true'])->assertForbidden();
        // RLS mode: the private object of another user is invisible, PUT
        // (replace an existing object) answers like a missing one.
        $this->rawUpload('docs', 'note.txt', 'theirs', 'text/plain', [], 'PUT')->assertNotFound();

        $object = StorageObject::query()->where('name', 'note.txt')->firstOrFail();
        $this->assertSame('mine', $this->disk()->get($object->diskKey()));
        $this->assertSame((string) $this->owner->id, $object->owner_id);

        $this->actAs($this->admin);
        $this->rawUpload('docs', 'note.txt', 'by admin', 'text/plain', ['x-upsert' => 'true'])->assertOk();
    }

    public function test_unknown_bucket_and_object_answer_404(): void
    {
        $this->rawUpload('nope', 'a.txt', 'x', 'text/plain')->assertNotFound()->assertJsonPath('error', 'bucket_not_found');
        $this->get('/storage/v1/object/docs/missing.txt')->assertNotFound()->assertJsonPath('error', 'not_found');
    }

    public function test_guests_cannot_use_authenticated_routes(): void
    {
        $this->rawUpload('docs', 'a.txt', 'x', 'text/plain')->assertOk();

        $this->asGuest();
        $this->rawUpload('docs', 'b.txt', 'x', 'text/plain')->assertUnauthorized();
        $this->get('/storage/v1/object/docs/a.txt', ['Accept' => 'application/json'])->assertUnauthorized();
    }
}
