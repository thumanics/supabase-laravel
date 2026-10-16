<?php

declare(strict_types=1);

namespace Tests\Feature\Storage;

use App\Models\User;
use Illuminate\Testing\TestResponse;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;

/**
 * Who writes into which bucket, by every write path (upload, replace,
 * upsert, copy, move, TUS, signed upload URL), run once per authorization
 * mode (BucketWriteAccessRlsTest, BucketWriteAccessPolicyTest): both modes
 * must answer the same.
 *
 * Rule: an account writes only into a bucket it sees and that takes its
 * writes: a bucket it owns, a bucket open to member uploads
 * (`allow_member_uploads`), or any bucket for a storage administrator. A
 * public bucket only opens reads (Supabase:
 * https://supabase.com/docs/guides/storage/buckets/fundamentals).
 *
 * Buckets of the fixture, seen by the member `other`:
 * - vault: private, administrators' bucket   -> invisible (404)
 * - brand: public, administrators' bucket    -> visible, not writable (403)
 * - team:  private, owned by `owner`          -> invisible (404)
 * - inbox: private, open to member uploads    -> visible and writable
 */
abstract class BucketWriteAccessTestCase extends StorageTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->bucket('vault');
        $this->bucket('brand', true);
        $this->bucket('team', false, ['owner_id' => (string) $this->owner->id]);
        $this->openBucket('inbox');

        $this->actAs($this->admin);
        $this->rawUpload('vault', 'plan.txt', 'admin plan', 'text/plain')->assertOk();
        $this->rawUpload('brand', 'logo.png', $this->png(), 'image/png')->assertOk();

        $this->actAs($this->owner);
        $this->rawUpload('team', 'notes.txt', 'team notes', 'text/plain')->assertOk();
        $this->rawUpload('inbox', 'mine.txt', 'owner file', 'text/plain')->assertOk();

        $this->actAs($this->other);
        $this->rawUpload('inbox', 'theirs.txt', 'other file', 'text/plain')->assertOk();
    }

    public function test_a_member_uploads_only_into_a_bucket_that_takes_their_writes(): void
    {
        $this->rawUpload('vault', 'x.txt', 'x', 'text/plain')->assertNotFound()->assertJsonPath('error', 'bucket_not_found');
        $this->rawUpload('team', 'x.txt', 'x', 'text/plain')->assertNotFound()->assertJsonPath('error', 'bucket_not_found');
        $this->rawUpload('brand', 'x.png', $this->png(), 'image/png')->assertForbidden()->assertJsonPath('error', 'unauthorized');
        $this->multipartUpload('brand', 'x.pdf', self::PDF)->assertForbidden();
        $this->rawUpload('inbox', 'x.txt', 'x', 'text/plain')->assertOk();

        // Replace / upsert of an object of a closed bucket.
        $this->rawUpload('brand', 'logo.png', $this->png(4, 4), 'image/png', ['x-upsert' => 'true'])->assertForbidden();
        $this->rawUpload('brand', 'logo.png', $this->png(4, 4), 'image/png', [], 'PUT')->assertForbidden();
        $this->rawUpload('vault', 'plan.txt', 'x', 'text/plain', [], 'PUT')->assertNotFound();

        $this->assertNoWriteBy($this->other, ['vault', 'brand', 'team']);
        $this->assertSame($this->png(), $this->disk()->get($this->object('brand', 'logo.png')->diskKey()));
    }

    public function test_a_member_copies_and_moves_only_into_a_bucket_that_takes_their_writes(): void
    {
        foreach (['vault' => 404, 'team' => 404, 'brand' => 403] as $bucket => $status) {
            $transfer = ['bucketId' => 'inbox', 'sourceKey' => 'theirs.txt', 'destinationBucket' => $bucket, 'destinationKey' => 'theirs.txt'];

            $this->postJson('/storage/v1/object/copy', $transfer)->assertStatus($status);
            $this->postJson('/storage/v1/object/move', $transfer)->assertStatus($status);
        }

        // A readable public object cannot be copied back into its closed bucket either.
        $this->postJson('/storage/v1/object/copy', ['bucketId' => 'brand', 'sourceKey' => 'logo.png', 'destinationKey' => 'copy.png'])->assertForbidden();
        // But into a bucket that takes the member's writes.
        $this->postJson('/storage/v1/object/copy', ['bucketId' => 'brand', 'sourceKey' => 'logo.png', 'destinationBucket' => 'inbox', 'destinationKey' => 'logo.png'])->assertOk();

        $this->assertNoWriteBy($this->other, ['vault', 'brand', 'team']);
        $this->assertSame('inbox', $this->object('inbox', 'theirs.txt')->bucket_id);

        $this->postJson('/storage/v1/object/move', ['bucketId' => 'inbox', 'sourceKey' => 'theirs.txt', 'destinationKey' => 'archive/theirs.txt'])
            ->assertOk()
            ->assertExactJson(['message' => 'Successfully moved']);
    }

    public function test_a_member_starts_a_resumable_upload_only_into_a_bucket_that_takes_their_writes(): void
    {
        $this->createUpload('vault', 'big.pdf')->assertNotFound();
        $this->createUpload('team', 'big.pdf')->assertNotFound();
        $this->createUpload('brand', 'big.pdf')->assertForbidden();

        $created = $this->createUpload('inbox', 'big.pdf')->assertCreated();
        $location = (string) parse_url((string) $created->headers->get('Location'), PHP_URL_PATH);
        $this->call('PATCH', $location, [], [], [], $this->server([
            'Tus-Resumable' => '1.0.0',
            'Upload-Offset' => '0',
            'Content-Type' => 'application/offset+octet-stream',
            'Accept' => 'application/json',
        ]), self::PDF)->assertNoContent();

        $this->assertSame((string) $this->other->id, $this->object('inbox', 'big.pdf')->owner_id);
        $this->assertNoWriteBy($this->other, ['vault', 'brand', 'team']);
    }

    public function test_a_signed_upload_url_only_writes_into_a_bucket_that_takes_the_signers_writes(): void
    {
        $this->postJson('/storage/v1/object/upload/sign/vault/x.txt')->assertNotFound();
        $this->postJson('/storage/v1/object/upload/sign/team/x.txt')->assertNotFound();
        $this->postJson('/storage/v1/object/upload/sign/brand/x.txt')->assertForbidden();

        // Minted while the bucket was open, used once it is closed: the rule
        // is checked again for the signer when the URL is used.
        $token = $this->postJson('/storage/v1/object/upload/sign/inbox/late.txt')->assertOk()->json('token');
        Bucket::query()->whereKey('inbox')->update(['allow_member_uploads' => false]);

        $this->putSigned('inbox', 'late.txt', $token)->assertNotFound();

        Bucket::query()->whereKey('inbox')->update(['allow_member_uploads' => true]);
        $this->putSigned('inbox', 'late.txt', $token)->assertOk();

        $this->assertNoWriteBy($this->other, ['vault', 'brand', 'team']);
    }

    public function test_the_bucket_owner_and_the_administrators_write_into_closed_buckets(): void
    {
        $this->actAs($this->owner);
        $this->rawUpload('team', 'more.txt', 'more', 'text/plain')->assertOk();
        $this->postJson('/storage/v1/object/move', ['bucketId' => 'inbox', 'sourceKey' => 'mine.txt', 'destinationBucket' => 'team', 'destinationKey' => 'mine.txt'])->assertOk();
        $this->rawUpload('brand', 'x.png', $this->png(), 'image/png')->assertForbidden();

        $this->actAs($this->admin);
        $this->rawUpload('vault', 'more.txt', 'more', 'text/plain')->assertOk();
        $this->rawUpload('brand', 'logo.png', $this->png(8, 8), 'image/png', ['x-upsert' => 'true'])->assertOk();
        $this->postJson('/storage/v1/object/copy', ['bucketId' => 'vault', 'sourceKey' => 'plan.txt', 'destinationBucket' => 'team', 'destinationKey' => 'plan.txt'])->assertOk();
    }

    public function test_an_administrator_opens_a_bucket_to_member_uploads(): void
    {
        $this->assertSame(['brand', 'inbox'], array_column($this->getJson('/storage/v1/bucket')->assertOk()->json(), 'id'));

        $this->actAs($this->admin);
        $this->putJson('/storage/v1/bucket/vault', ['allow_member_uploads' => true])->assertOk();
        $this->postJson('/storage/v1/bucket', ['name' => 'drop', 'allow_member_uploads' => true])->assertOk();
        $this->getJson('/storage/v1/bucket/drop')->assertOk()->assertJsonPath('allow_member_uploads', true)->assertJsonPath('public', false);

        $this->actAs($this->other);
        $this->assertSame(['brand', 'drop', 'inbox', 'vault'], array_column($this->getJson('/storage/v1/bucket')->assertOk()->json(), 'id'));
        $this->rawUpload('vault', 'x.txt', 'x', 'text/plain')->assertOk();
        $this->rawUpload('drop', 'x.txt', 'x', 'text/plain')->assertOk();

        // Opening a bucket opens writes, not the objects of others.
        $this->get('/storage/v1/object/vault/plan.txt')->assertNotFound();
        $this->assertSame(['x.txt'], array_column($this->postJson('/storage/v1/object/list/vault')->assertOk()->json(), 'name'));
    }

    /**
     * Chosen behaviour: parity with Supabase Storage. A taken name answers
     * 409 duplicate to whoever may write into the bucket, also when the
     * object belongs to someone else and is invisible to them (object names
     * are unique per bucket: a writer learns that the name exists; accepted
     * and documented in the packages/storage README). Where the caller
     * cannot write, taken and free names answer the same 403 / 404.
     */
    public function test_a_taken_name_answers_409_like_supabase(): void
    {
        // inbox/mine.txt belongs to `owner` and is invisible to `other`.
        $this->get('/storage/v1/object/inbox/mine.txt')->assertNotFound();

        $this->rawUpload('inbox', 'mine.txt', 'x', 'text/plain')->assertStatus(409)->assertJsonPath('error', 'duplicate');
        $this->postJson('/storage/v1/object/copy', ['bucketId' => 'inbox', 'sourceKey' => 'theirs.txt', 'destinationKey' => 'mine.txt'])->assertStatus(409);
        $this->postJson('/storage/v1/object/move', ['bucketId' => 'inbox', 'sourceKey' => 'theirs.txt', 'destinationKey' => 'mine.txt'])->assertStatus(409);
        $this->postJson('/storage/v1/object/upload/sign/inbox/mine.txt')->assertStatus(409);
        $this->createUpload('inbox', 'mine.txt')->assertStatus(409);
        // Overwriting it is refused; replacing (PUT) an unreadable object answers like a missing one.
        $this->rawUpload('inbox', 'mine.txt', 'x', 'text/plain', ['x-upsert' => 'true'])->assertForbidden();
        $this->rawUpload('inbox', 'mine.txt', 'x', 'text/plain', [], 'PUT')->assertNotFound();
        $this->rawUpload('inbox', 'free.txt', 'x', 'text/plain', [], 'PUT')->assertNotFound();

        // Where the member cannot write, a taken name and a free one answer alike.
        $this->rawUpload('brand', 'logo.png', 'x', 'text/plain')->assertForbidden();
        $this->rawUpload('brand', 'free.png', 'x', 'text/plain')->assertForbidden();
        $this->rawUpload('vault', 'plan.txt', 'x', 'text/plain')->assertNotFound();
        $this->rawUpload('vault', 'free.txt', 'x', 'text/plain')->assertNotFound();

        $this->assertSame('owner file', $this->disk()->get($this->object('inbox', 'mine.txt')->diskKey()));
        $this->assertSame((string) $this->owner->id, $this->object('inbox', 'mine.txt')->owner_id);
    }

    public function test_listing_a_bucket_the_member_cannot_see_answers_404(): void
    {
        $this->postJson('/storage/v1/object/list/vault')->assertNotFound()->assertJsonPath('error', 'bucket_not_found');
        $this->postJson('/storage/v1/object/list/team')->assertNotFound();
        $this->postJson('/storage/v1/object/list/missing')->assertNotFound()->assertJsonPath('error', 'bucket_not_found');

        $this->assertSame(['logo.png'], array_column($this->postJson('/storage/v1/object/list/brand')->assertOk()->json(), 'name'));
        $this->assertSame(['theirs.txt'], array_column($this->postJson('/storage/v1/object/list/inbox')->assertOk()->json(), 'name'));

        $this->actAs($this->owner);
        $this->assertSame(['notes.txt'], array_column($this->postJson('/storage/v1/object/list/team')->assertOk()->json(), 'name'));
    }

    public function test_a_signed_upload_url_stops_working_once_its_signer_is_blocked(): void
    {
        $token = $this->postJson('/storage/v1/object/upload/sign/inbox/signed.txt')->assertOk()->json('token');

        $this->other->forceFill(['is_blocked' => true])->saveQuietly();

        $this->asGuest();
        $this->putSigned('inbox', 'signed.txt', $token)
            ->assertForbidden()
            ->assertJsonPath('message', 'The user who signed this URL can no longer upload');
        $this->assertDatabaseMissing('storage_objects', ['name' => 'signed.txt']);

        $this->other->forceFill(['is_blocked' => false])->saveQuietly();
        $this->putSigned('inbox', 'signed.txt', $token)->assertOk();
        $this->assertSame((string) $this->other->id, $this->object('inbox', 'signed.txt')->owner_id);
    }

    /**
     * @param  list<string>  $buckets
     */
    private function assertNoWriteBy(User $user, array $buckets): void
    {
        $this->assertSame(0, StorageObject::query()
            ->whereIn('bucket_id', $buckets)
            ->where('owner_id', (string) $user->id)
            ->count());
    }

    private function object(string $bucket, string $name): StorageObject
    {
        return StorageObject::query()->where('bucket_id', $bucket)->where('name', $name)->firstOrFail();
    }

    private function createUpload(string $bucket, string $name): TestResponse
    {
        $metadata = implode(',', [
            'bucketName '.base64_encode($bucket),
            'objectName '.base64_encode($name),
            'contentType '.base64_encode('application/pdf'),
        ]);

        return $this->call('POST', '/storage/v1/upload/resumable', [], [], [], $this->server([
            'Tus-Resumable' => '1.0.0',
            'Upload-Length' => (string) strlen(self::PDF),
            'Upload-Metadata' => $metadata,
            'Accept' => 'application/json',
        ]));
    }

    private function putSigned(string $bucket, string $name, string $token): TestResponse
    {
        return $this->call('PUT', "/storage/v1/object/upload/sign/{$bucket}/{$name}?token={$token}", [], [], [], $this->server([
            'Content-Type' => 'text/plain',
            'Accept' => 'application/json',
        ]), 'uploaded by url');
    }
}
