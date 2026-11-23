<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\ThirdPartyIssuer;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use SupabaseLaravel\Auth\Services\KeyManager;
use SupabaseLaravel\Rls\Facades\Rls;
use SupabaseLaravel\Storage\Models\StorageObject;
use Tests\Feature\Storage\StorageTestCase;

/**
 * What a third-party token reaches in the storage. The storage runs in its
 * RLS mode: the row policies of the bucket and object tables decide, and
 * they were written for accounts (owner compared with auth.uid(), which is
 * null for a third-party caller). Such a caller therefore reads what
 * everybody reads and writes nothing, until an administrator adds a policy
 * written against the claims of its token.
 */
class ThirdPartyStorageTest extends StorageTestCase
{
    private const ISSUER = 'https://securetoken.example.com/project-1';

    private const JWKS = 'https://keys.example.com/jwks.json';

    protected ?bool $storageRlsMode = true;

    private static ?string $pem = null;

    /** @var array<string, string>|null */
    private static ?array $jwk = null;

    private ThirdPartyIssuer $issuer;

    protected function setUp(): void
    {
        parent::setUp();

        if (self::$pem === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            self::assertNotFalse($key, 'OpenSSL could not make a key (is OPENSSL_CONF set?)');
            openssl_pkey_export($key, $pem);
            $details = openssl_pkey_get_details($key);
            self::assertIsArray($details);
            self::$pem = (string) $pem;
            self::$jwk = ['kty' => 'RSA', 'use' => 'sig', 'kid' => 'rsa-1', 'n' => KeyManager::base64url($details['rsa']['n']), 'e' => KeyManager::base64url($details['rsa']['e'])];
        }

        config(['supabase-auth.sso.url.allow_private' => false, 'supabase-auth.sso.url.resolve_dns' => false]);
        Http::fake([self::JWKS => Http::response(['keys' => [self::$jwk]])]);

        $this->issuer = ThirdPartyIssuer::query()->create([
            'name' => 'Firebase', 'issuer' => self::ISSUER, 'jwks_url' => self::JWKS, 'audiences' => ['project-1'],
            'claims' => ['sub' => 'sub', 'email' => 'email', 'role' => null], 'allowed_roles' => [], 'tables' => [], 'storage' => true, 'enabled' => true,
        ]);

        // A private bucket of a member, a bucket open to the uploads of the
        // members, and a public one: each with a file of an account.
        $this->bucket('team', false, ['owner_id' => (string) $this->owner->id]);
        $this->openBucket('inbox');
        $this->bucket('brand', true);

        $this->actAs($this->owner);
        $this->rawUpload('team', 'notes.txt', 'team notes', 'text/plain')->assertOk();
        $this->rawUpload('inbox', 'mine.txt', 'owner file', 'text/plain')->assertOk();
        $this->actAs($this->admin);
        $this->rawUpload('brand', 'logo.txt', 'public file', 'text/plain')->assertOk();
    }

    public function test_a_third_party_caller_reads_what_everybody_reads_and_nothing_of_an_account(): void
    {
        // The numeric subject of the owner, to try to pass for it.
        $token = $this->token(['sub' => (string) $this->owner->id, 'app_metadata' => ['roles' => ['admin']]]);

        // Buckets: the private one of a member is invisible.
        $buckets = array_column($this->as($token, 'GET', '/storage/v1/bucket')->assertOk()->json(), 'id');
        $this->assertNotContains('team', $buckets);
        $this->assertContains('brand', $buckets);
        $this->as($token, 'GET', '/storage/v1/bucket/team')->assertNotFound();

        // Objects: none of an account, even in the bucket open to the members.
        $this->as($token, 'POST', '/storage/v1/object/list/inbox', ['prefix' => ''])->assertOk()->assertExactJson([]);
        $this->as($token, 'GET', '/storage/v1/object/authenticated/inbox/mine.txt')->assertNotFound();
        $this->as($token, 'GET', '/storage/v1/object/authenticated/team/notes.txt')->assertNotFound();
        $this->as($token, 'DELETE', '/storage/v1/object/inbox/mine.txt')->assertNotFound();
        $this->as($token, 'POST', '/storage/v1/object/sign/inbox/mine.txt', ['expiresIn' => 60])->assertNotFound();

        // What is public stays public.
        $this->as($token, 'GET', '/storage/v1/object/authenticated/brand/logo.txt')->assertOk();

        // Nothing can be written, not even where every member may: the object
        // would have to belong to an account.
        $this->as($token, 'POST', '/storage/v1/object/inbox/forged.txt', [], 'forged')->assertStatus(403);
        $this->as($token, 'POST', '/storage/v1/object/brand/forged.txt', [], 'forged')->assertStatus(403);
        $this->as($token, 'POST', '/storage/v1/bucket', ['id' => 'mine', 'name' => 'mine'])->assertStatus(403);

        $this->assertSame(['logo.txt', 'mine.txt', 'notes.txt'], Rls::asService(fn (): array => StorageObject::query()->orderBy('name')->pluck('name')->all()));
        $this->assertTrue($this->disk()->exists(StorageObject::query()->where('name', 'mine.txt')->firstOrFail()->diskKey()));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function as(string $token, string $method, string $uri, array $data = [], ?string $content = null): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $headers = ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'];

        if ($content !== null) {
            return $this->call($method, $uri, [], [], [], $this->server($headers + ['Content-Type' => 'text/plain']), $content);
        }

        return $this->json($method, $uri, $data, $headers);
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function token(array $claims): string
    {
        return JWT::encode($claims + ['iss' => self::ISSUER, 'aud' => 'project-1', 'iat' => time(), 'exp' => time() + 300], (string) self::$pem, 'RS256', 'rsa-1');
    }
}
