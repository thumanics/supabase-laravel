<?php

namespace Tests\Feature\Storage;

use Illuminate\Testing\TestResponse;
use SupabaseLaravel\Storage\Models\ResumableUpload;
use SupabaseLaravel\Storage\Models\StorageObject;

/**
 * TUS 1.0.0 at /storage/v1/upload/resumable: bounded chunks on the private
 * disk, offset checks, owner-only access, MIME sniffing after assembly.
 */
class ResumableUploadTest extends StorageTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->openBucket('docs');
        $this->actAs($this->owner);
    }

    /**
     * @param  array<string, string>  $extra
     */
    private function createUpload(string $name, int $length, string $bucket = 'docs', array $extra = [], string $body = ''): TestResponse
    {
        $metadata = implode(',', [
            'bucketName '.base64_encode($bucket),
            'objectName '.base64_encode($name),
            'contentType '.base64_encode('application/pdf'),
            'cacheControl '.base64_encode('60'),
        ]);

        return $this->call('POST', '/storage/v1/upload/resumable', [], [], [], $this->server(array_merge([
            'Tus-Resumable' => '1.0.0',
            'Upload-Length' => (string) $length,
            'Upload-Metadata' => $metadata,
            'Accept' => 'application/json',
        ], $extra)), $body);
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

    private function path(TestResponse $response): string
    {
        return (string) parse_url((string) $response->headers->get('Location'), PHP_URL_PATH);
    }

    public function test_a_file_is_uploaded_in_several_chunks(): void
    {
        $this->call('OPTIONS', '/storage/v1/upload/resumable')
            ->assertNoContent()
            ->assertHeader('Tus-Version', '1.0.0')
            ->assertHeader('Tus-Extension', 'creation,creation-with-upload,termination,expiration');

        $created = $this->createUpload('big/report.pdf', strlen(self::PDF))
            ->assertCreated()
            ->assertHeader('Tus-Resumable', '1.0.0');
        $location = $this->path($created);
        $this->assertMatchesRegularExpression('#^/storage/v1/upload/resumable/[0-9a-f-]{36}$#', $location);

        $parts = str_split(self::PDF, 20);
        $offset = 0;

        foreach ($parts as $index => $part) {
            $this->get($location)->assertOk()->assertHeader('Upload-Offset', (string) $offset);

            $offset += strlen($part);
            $this->sendChunk($location, $offset - strlen($part), $part)
                ->assertNoContent()
                ->assertHeader('Upload-Offset', (string) $offset);

            if ($index < count($parts) - 1) {
                $this->assertDatabaseMissing('storage_objects', ['name' => 'big/report.pdf']);
            }
        }

        $object = StorageObject::query()->where('name', 'big/report.pdf')->firstOrFail();
        $this->assertSame(self::PDF, $this->disk()->get($object->diskKey()));
        $this->assertSame('application/pdf', $object->mimeType());
        $this->assertSame('max-age=60', $object->metadata['cacheControl']);
        $this->assertSame((string) $this->owner->id, $object->owner_id);

        $this->assertDatabaseCount('storage_resumable_uploads', 0);
        $this->assertSame([$object->diskKey()], $this->disk()->allFiles(), 'chunks are removed after assembly');
        $this->get($location)->assertNotFound();
    }

    public function test_offsets_versions_and_content_types_are_checked(): void
    {
        $location = $this->path($this->createUpload('a.pdf', strlen(self::PDF))->assertCreated());

        $this->sendChunk($location, 5, 'abc')->assertStatus(409)->assertHeader('Upload-Offset', '0');

        $this->call('PATCH', $location, [], [], [], $this->server([
            'Tus-Resumable' => '1.0.0', 'Upload-Offset' => '0', 'Content-Type' => 'text/plain', 'Accept' => 'application/json',
        ]), 'abc')->assertStatus(415);

        $this->call('PATCH', $location, [], [], [], $this->server([
            'Upload-Offset' => '0', 'Content-Type' => 'application/offset+octet-stream', 'Accept' => 'application/json',
        ]), 'abc')->assertStatus(412);

        $this->sendChunk($location, 0, self::PDF.'extra')->assertStatus(413);
    }

    public function test_chunks_are_bounded(): void
    {
        config(['supabase-storage.resumable.chunk_max_bytes' => 10]);

        $location = $this->path($this->createUpload('a.pdf', strlen(self::PDF))->assertCreated());

        $this->sendChunk($location, 0, substr(self::PDF, 0, 11))->assertStatus(413);
        $this->sendChunk($location, 0, substr(self::PDF, 0, 10))->assertNoContent()->assertHeader('Upload-Offset', '10');
    }

    public function test_size_limit_upsert_and_authorization_are_checked_at_creation(): void
    {
        $this->openBucket('small', false, ['file_size_limit' => 10]);
        $this->createUpload('a.pdf', 11, 'small')->assertStatus(413);

        $this->rawUpload('docs', 'exists.pdf', self::PDF, 'application/pdf')->assertOk();
        $this->createUpload('exists.pdf', 10)->assertStatus(409);
        $this->createUpload('exists.pdf', 10, 'docs', ['x-upsert' => 'true'])->assertCreated();

        $this->actAs($this->other);
        $this->createUpload('exists.pdf', 10, 'docs', ['x-upsert' => 'true'])->assertForbidden();
        $this->createUpload('../x.pdf', 10)->assertStatus(400);

        $this->asGuest();
        $this->createUpload('guest.pdf', 10)->assertUnauthorized();
    }

    public function test_another_user_cannot_see_or_feed_an_upload(): void
    {
        $location = $this->path($this->createUpload('a.pdf', strlen(self::PDF))->assertCreated());

        $this->actAs($this->other);
        $this->get($location)->assertNotFound();
        $this->sendChunk($location, 0, 'abc')->assertNotFound();
        $this->delete($location)->assertNotFound();

        $this->actAs($this->owner);
        $this->delete($location, [], ['Tus-Resumable' => '1.0.0'])->assertNoContent();
        $this->assertDatabaseCount('storage_resumable_uploads', 0);
    }

    public function test_the_assembled_content_is_sniffed(): void
    {
        $this->openBucket('pdfs', false, ['allowed_mime_types' => ['application/pdf']]);
        $content = 'this is not a pdf at all';
        $location = $this->path($this->createUpload('fake.pdf', strlen($content), 'pdfs')->assertCreated());

        $this->sendChunk($location, 0, $content)->assertStatus(415);

        $this->assertDatabaseCount('storage_objects', 0);
        $this->assertDatabaseCount('storage_resumable_uploads', 0);
        $this->assertSame([], $this->disk()->allFiles());
    }

    public function test_pending_uploads_per_user_are_limited_and_expire(): void
    {
        config(['supabase-storage.resumable.max_pending_per_user' => 2]);

        $first = $this->path($this->createUpload('1.pdf', 10)->assertCreated());
        $this->createUpload('2.pdf', 10)->assertCreated();
        $this->createUpload('3.pdf', 10)->assertStatus(429);

        $this->travel(2)->days();

        $this->get($first)->assertStatus(410);
        $this->createUpload('4.pdf', 10)->assertCreated();
        $this->assertSame(1, ResumableUpload::query()->count());

        $this->travel(2)->days();
        $this->artisan('supabase-storage:prune-uploads')->assertSuccessful();
        $this->assertSame(0, ResumableUpload::query()->count());
    }

    public function test_creation_with_upload_sends_the_first_chunk_in_the_post(): void
    {
        $first = substr(self::PDF, 0, 20);
        $created = $this->createUpload('cwu.pdf', strlen(self::PDF), 'docs', ['Content-Type' => 'application/offset+octet-stream'], $first)
            ->assertCreated()
            ->assertHeader('Upload-Offset', '20');
        $location = $this->path($created);

        $this->get($location)->assertOk()->assertHeader('Upload-Offset', '20');
        $this->sendChunk($location, 20, substr(self::PDF, 20))->assertNoContent();

        $object = StorageObject::query()->where('name', 'cwu.pdf')->firstOrFail();
        $this->assertSame(self::PDF, $this->disk()->get($object->diskKey()));
        $this->assertDatabaseCount('storage_resumable_uploads', 0);
    }

    public function test_creation_with_upload_can_carry_the_whole_file(): void
    {
        $this->createUpload('whole.pdf', strlen(self::PDF), 'docs', ['Content-Type' => 'application/offset+octet-stream'], self::PDF)
            ->assertCreated()
            ->assertHeader('Upload-Offset', (string) strlen(self::PDF));

        $this->assertDatabaseHas('storage_objects', ['name' => 'whole.pdf']);
        $this->assertDatabaseCount('storage_resumable_uploads', 0);
    }

    public function test_creation_with_upload_refuses_bad_bodies(): void
    {
        $this->createUpload('a.pdf', 10, 'docs', ['Content-Type' => 'application/offset+octet-stream'], str_repeat('x', 11))->assertStatus(413);
        $this->assertDatabaseCount('storage_resumable_uploads', 0);

        $this->createUpload('b.pdf', 10, 'docs', ['Content-Type' => 'text/plain'], 'abc')->assertStatus(415);
        $this->assertDatabaseCount('storage_resumable_uploads', 0);

        $this->createUpload('c.pdf', 10, 'docs', ['Content-Type' => 'application/offset+octet-stream'])
            ->assertCreated()
            ->assertHeader('Upload-Offset', '0');
    }

    public function test_user_metadata_and_upsert_are_honoured(): void
    {
        $this->rawUpload('docs', 'meta.pdf', self::PDF, 'application/pdf')->assertOk();

        $location = $this->path($this->createUpload('meta.pdf', strlen(self::PDF), 'docs', [
            'x-upsert' => 'true',
            'Upload-Metadata' => implode(',', [
                'bucketName '.base64_encode('docs'),
                'objectName '.base64_encode('meta.pdf'),
                'contentType '.base64_encode('application/pdf'),
                'metadata '.base64_encode(json_encode(['author' => 'jane'])),
            ]),
        ])->assertCreated());

        $this->sendChunk($location, 0, self::PDF)->assertNoContent();

        $object = StorageObject::query()->where('name', 'meta.pdf')->firstOrFail();
        $this->assertSame(['author' => 'jane'], $object->user_metadata);

        $this->createUpload('x.pdf', 10, 'docs', ['Upload-Metadata' => 'bucketName '.base64_encode('docs').',objectName '.base64_encode('x.pdf').',metadata '.base64_encode('nope')])
            ->assertStatus(400);
    }

    public function test_the_tus_version_is_required_on_creation_and_the_length_too(): void
    {
        $this->call('POST', '/storage/v1/upload/resumable', [], [], [], $this->server(['Accept' => 'application/json', 'Upload-Length' => '5']))
            ->assertStatus(412)
            ->assertHeader('Tus-Version', '1.0.0');

        $this->call('POST', '/storage/v1/upload/resumable', [], [], [], $this->server(['Accept' => 'application/json', 'Tus-Resumable' => '1.0.0']))
            ->assertStatus(400);
    }
}
