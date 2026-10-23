<?php

namespace Tests\Feature\Storage;

use SupabaseLaravel\Storage\Models\StorageObject;

/**
 * Signed download and upload URLs: a private object is reachable only by its
 * owner or through a valid, unexpired, untampered token.
 */
class SignedUrlTest extends StorageTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->openBucket('private');
        $this->actAs($this->owner);
        $this->rawUpload('private', 'folder/report 1.pdf', self::PDF, 'application/pdf')->assertOk();
        $this->rawUpload('private', 'other.txt', 'other file', 'text/plain')->assertOk();
    }

    private function signedUrl(string $path = 'folder/report%201.pdf', int $expiresIn = 60): string
    {
        $signed = $this->postJson("/storage/v1/object/sign/private/{$path}", ['expiresIn' => $expiresIn])
            ->assertOk()
            ->json('signedURL');

        $this->assertStringStartsWith('/object/sign/private/folder/report%201.pdf?token=', $signed);

        return '/storage/v1'.$signed;
    }

    public function test_a_signed_url_gives_access_without_authentication(): void
    {
        $url = $this->signedUrl();

        $this->asGuest();
        $response = $this->get($url)->assertOk();
        $this->assertSame(self::PDF, $response->streamedContent());
        $response->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_a_private_object_is_not_reachable_without_a_token(): void
    {
        $this->asGuest();

        $this->getJson('/storage/v1/object/sign/private/folder/report%201.pdf')->assertStatus(400)->assertJsonPath('error', 'invalid_signature');
        $this->getJson('/storage/v1/object/public/private/folder/report%201.pdf')->assertNotFound();
        $this->getJson('/storage/v1/object/private/folder/report%201.pdf')->assertUnauthorized();
    }

    public function test_an_expired_signed_url_is_refused(): void
    {
        $url = $this->signedUrl(expiresIn: 30);

        $this->asGuest();
        $this->travel(31)->seconds();

        $this->getJson($url)->assertStatus(400)->assertJsonPath('message', 'The signed URL has expired');
    }

    public function test_a_tampered_token_is_refused(): void
    {
        $url = $this->signedUrl();
        [$base, $token] = explode('?token=', $url);
        [$header, $payload, $signature] = explode('.', $token);

        $this->asGuest();

        $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true);
        $claims['exp'] += 3600;
        $forged = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');
        $this->getJson("{$base}?token={$header}.{$forged}.{$signature}")->assertStatus(400)->assertJsonPath('error', 'invalid_signature');

        $this->getJson("{$base}?token={$header}.{$payload}.".strrev($signature))->assertStatus(400);

        $this->getJson("/storage/v1/object/sign/private/other.txt?token={$token}")
            ->assertStatus(400)
            ->assertJsonPath('message', 'The token does not match this object');
    }

    public function test_batch_signing_reports_unreadable_paths(): void
    {
        $this->actAs($this->other);
        $this->rawUpload('private', 'mine.txt', 'mine', 'text/plain')->assertOk();

        $results = $this->postJson('/storage/v1/object/sign/private', ['expiresIn' => 60, 'paths' => ['mine.txt', 'other.txt']])
            ->assertOk()
            ->json();

        $this->assertNull($results[0]['error']);
        $this->assertStringStartsWith('/object/sign/private/mine.txt?token=', $results[0]['signedURL']);
        $this->assertNull($results[1]['signedURL']);
        $this->assertNotNull($results[1]['error']);
    }

    public function test_the_lifetime_of_a_signed_url_is_bounded(): void
    {
        config(['supabase-storage.signed_url_max_ttl' => 100]);

        $this->postJson('/storage/v1/object/sign/private/other.txt', ['expiresIn' => 101])->assertStatus(400);
        $this->postJson('/storage/v1/object/sign/private/other.txt', ['expiresIn' => 0])->assertStatus(400);
    }

    public function test_a_signed_upload_url_writes_on_behalf_of_the_signer(): void
    {
        $response = $this->postJson('/storage/v1/object/upload/sign/private/uploads/new.txt')->assertOk();
        $url = '/storage/v1'.$response->json('url');

        $this->asGuest();
        $this->call('PUT', $url, [], [], [], $this->server(['Content-Type' => 'text/plain', 'Accept' => 'application/json']), 'via signed url')
            ->assertOk()
            ->assertJsonPath('Key', 'private/uploads/new.txt');

        $object = StorageObject::query()->where('name', 'uploads/new.txt')->firstOrFail();
        $this->assertSame((string) $this->owner->id, $object->owner_id);
        $this->assertSame('via signed url', $this->disk()->get($object->diskKey()));

        $this->call('PUT', $url, [], [], [], $this->server(['Content-Type' => 'text/plain', 'Accept' => 'application/json']), 'again')
            ->assertStatus(409);

        $token = $response->json('token');
        $this->getJson("/storage/v1/object/sign/private/uploads/new.txt?token={$token}")->assertStatus(400);
    }

    public function test_a_download_token_cannot_upload(): void
    {
        $url = $this->signedUrl();
        $token = explode('?token=', $url)[1];

        $this->asGuest();
        $this->call('PUT', "/storage/v1/object/upload/sign/private/folder/report%201.pdf?token={$token}", [], [], [], $this->server(['Content-Type' => 'text/plain', 'Accept' => 'application/json']), 'overwrite')
            ->assertStatus(400);
    }
}
