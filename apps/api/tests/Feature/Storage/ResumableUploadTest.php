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
    private function createUpload(string $name, int $length, string $bucket = 'docs', array $extra = []): TestResponse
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
        ], $extra)));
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
            ->assertHeader('Tus-Extension', 'creation,termination,expiration');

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
}
