<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Models\StorageS3Key;
use App\Services\Storage\VaultS3Credentials;
use App\Services\Tokens\AccessTokens;
use App\Services\Tokens\AccessTokenScopes;
use App\Services\Vault\Vault;
use Illuminate\Support\Facades\DB;
use Spatie\Activitylog\Models\Activity;
use SupabaseLaravel\Storage\Models\Bucket;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > Stockage > Accès S3: an administrator creates and revokes the
 * access keys of the S3 endpoint. The secret is shown once, kept in the
 * vault, and never listed, logged or reachable with a token.
 */
class StorageS3KeysTest extends AuthTestCase
{
    private const URL = '/api/studio/storage/s3-keys';

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['docs', 'media'] as $id) {
            (new Bucket)->forceFill(['id' => $id, 'name' => $id, 'public' => false])->save();
        }
    }

    public function test_an_administrator_creates_a_key_whose_secret_is_shown_once_and_kept_in_the_vault(): void
    {
        $admin = $this->makeUser('admin');
        $device = $this->browserLogin($admin);

        $created = $this->send($device, 'POST', self::URL, [
            'name' => 'Nightly backup',
            'buckets' => ['docs'],
            'read_only' => true,
            'expires_at' => now()->addMonth()->toIso8601String(),
        ])->assertCreated();

        $accessKeyId = (string) $created->json('data.access_key_id');
        $secret = (string) $created->json('data.secret_access_key');
        $this->assertMatchesRegularExpression('/^SL[A-Z0-9]{18}$/', $accessKeyId);
        $this->assertSame(40, strlen($secret));
        $created->assertJsonPath('data.buckets', ['docs'])->assertJsonPath('data.read_only', true)->assertJsonPath('data.status', 'active');

        // In the vault, encrypted; not in the table, the list or the audit log.
        $this->assertSame($secret, app(Vault::class)->get(VaultS3Credentials::secretName($accessKeyId)));
        $this->assertStringNotContainsString($secret, (string) json_encode([DB::table('storage_s3_keys')->get(), DB::table('vault_secrets')->get(), Activity::query()->get()->toArray()]));

        $list = $this->send($device, 'GET', self::URL)->assertOk();
        $list->assertJsonPath('data.keys.0.access_key_id', $accessKeyId)
            ->assertJsonPath('data.meta.region', 'us-east-1')
            ->assertJsonPath('data.meta.enabled', true);
        $this->assertEmpty(array_diff(['docs', 'media'], (array) $list->json('data.meta.buckets')));
        $this->assertStringEndsWith('/storage/v1/s3', (string) $list->json('data.meta.endpoint'));
        $this->assertStringNotContainsString($secret, (string) $list->getContent());
        $this->assertArrayNotHasKey('secret_access_key', $list->json('data.keys.0'));

        $activity = Activity::query()->where('event', 'storage_s3_key.created')->firstOrFail();
        $this->assertSame($accessKeyId, $activity->properties['access_key_id']);
        $this->assertSame($admin->id, $activity->causer_id);
    }

    public function test_a_key_needs_existing_buckets(): void
    {
        $device = $this->browserLogin($this->makeUser('admin'));

        $this->send($device, 'POST', self::URL, ['name' => 'x', 'buckets' => [], 'read_only' => true])->assertStatus(422);
        $this->send($device, 'POST', self::URL, ['name' => 'x', 'buckets' => ['nowhere'], 'read_only' => true])->assertStatus(422);
        $this->send($device, 'POST', self::URL, ['name' => 'x', 'buckets' => ['docs'], 'read_only' => true, 'expires_at' => now()->subDay()->toIso8601String()])->assertStatus(422);
        $this->assertSame(0, StorageS3Key::query()->count());
    }

    public function test_revoking_a_key_destroys_its_secret(): void
    {
        $device = $this->browserLogin($this->makeUser('admin'));
        $created = $this->send($device, 'POST', self::URL, ['name' => 'rclone', 'buckets' => ['docs', 'media'], 'read_only' => false])->assertCreated();
        $accessKeyId = (string) $created->json('data.access_key_id');
        $resolver = app(VaultS3Credentials::class);

        $credential = $resolver->resolve($accessKeyId);
        $this->assertNotNull($credential);
        $this->assertSame(['docs', 'media'], $credential->buckets);
        $this->assertFalse($credential->readOnly);

        $this->send($device, 'DELETE', self::URL.'/'.$created->json('data.id'))->assertOk()->assertJsonPath('data.status', 'revoked');

        $this->assertNull($resolver->resolve($accessKeyId));
        $this->assertNull(app(Vault::class)->get(VaultS3Credentials::secretName($accessKeyId)));
        $this->assertNotNull(Activity::query()->where('event', 'storage_s3_key.revoked')->first());
        $this->send($device, 'DELETE', self::URL.'/999999')->assertNotFound();
    }

    public function test_only_an_administrator_with_a_fresh_session_manages_the_keys_and_never_a_token(): void
    {
        $guest = ['jar' => []];
        $this->send($guest, 'GET', self::URL)->assertStatus(401);

        $member = $this->browserLogin($this->makeUser());
        $this->send($member, 'GET', self::URL)->assertStatus(403);
        $this->send($member, 'POST', self::URL, ['name' => 'x', 'buckets' => ['docs'], 'read_only' => true])->assertStatus(403);

        $admin = $this->makeUser('admin');
        $token = ['token' => app(AccessTokens::class)->create($admin, 'all', AccessTokenScopes::ALL, now()->addDay())['plain']];
        $this->send($token, 'GET', self::URL)->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->send($token, 'POST', self::URL, ['name' => 'x', 'buckets' => ['docs'], 'read_only' => true])->assertStatus(403);

        $device = $this->browserLogin($admin);
        $this->travel(10)->minutes();
        $this->send($device, 'POST', self::URL, ['name' => 'x', 'buckets' => ['docs'], 'read_only' => true])
            ->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->assertSame(0, StorageS3Key::query()->count());
    }
}
