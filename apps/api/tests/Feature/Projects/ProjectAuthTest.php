<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectApiKey;
use App\Models\User;
use App\Platform\ProjectApiKeys;
use App\Projects\Auth\ProjectKeyManager;
use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use App\Projects\ProjectSecrets;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Auth\Contracts\SmsSender;
use SupabaseLaravel\Auth\Models\SigningKey;
use SupabaseLaravel\Auth\Services\Jwt;
use SupabaseLaravel\Auth\Services\KeyManager;

/**
 * Step 9: the access tokens, the signing keys and the API keys of a project
 * are its own. Both projects share the database of the tests, so the same
 * account and the same session exist in A and in B: only what this step adds
 * tells them apart.
 */
class ProjectAuthTest extends ProjectsTestCase
{
    private const PASSWORD = 'P@sser13-Test';

    private const HOST_A = 'a.projects.test';

    private const HOST_B = 'b.projects.test';

    private PlatformProject $a;

    private PlatformProject $b;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Role::findOrCreate('user', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->installPlatform();
        config(['projects.mode' => 'registry']);

        $this->a = $this->registerProject('a', self::HOST_A);
        $this->b = $this->registerProject('b', self::HOST_B);

        foreach ([$this->a, $this->b] as $project) {
            $this->giveKeyring($project, app(ProjectKeyManager::class)->newKeyring());
        }
    }

    private function giveKeyring(PlatformProject $project, string $keyring): void
    {
        app(ProjectSecrets::class)->put($project->id, ProjectSecrets::JWT_KEYS, $keyring);
    }

    private function keyringOf(PlatformProject $project): string
    {
        return (string) app(ProjectSecrets::class)->get(app(ProjectRegistry::class)->toProject($project), ProjectSecrets::JWT_KEYS);
    }

    private function user(): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'password' => Hash::make(self::PASSWORD),
            'session_normal' => 120,
            'session_expiration' => 420,
        ]);
        $user->forceFill(['otp_enabled' => false])->save();
        $user->assignRole('user');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    private function call2(string $host, string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('api');

        return $this->atHost($host)->json($method, $uri, $data, $headers);
    }

    private function login(string $host, User $user): string
    {
        return (string) $this->call2($host, 'POST', '/auth/v1/token?grant_type=password', [
            'email' => $user->email,
            'password' => self::PASSWORD,
            'device_name' => 'phone',
        ])->assertOk()->json('access_token');
    }

    /** @return array<string, mixed> */
    private function claims(string $token): array
    {
        return json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
    }

    /** @return list<string> */
    private function jwksOf(string $host): array
    {
        return array_column($this->call2($host, 'GET', '/auth/v1/.well-known/jwks.json')->assertOk()->json('keys'), 'kid');
    }

    public function test_each_project_publishes_its_own_keys(): void
    {
        $kidsA = $this->jwksOf(self::HOST_A);
        $kidsB = $this->jwksOf(self::HOST_B);

        $this->assertCount(1, $kidsA);
        $this->assertCount(1, $kidsB);
        $this->assertNotSame($kidsA, $kidsB);
        $this->assertSame(0, SigningKey::query()->count(), 'a keyring never writes the table of the project database');
    }

    public function test_a_token_names_its_project_and_is_refused_by_another(): void
    {
        $user = $this->user();
        $token = $this->login(self::HOST_A, $user);
        $claims = $this->claims($token);

        $this->assertSame($this->a->ref, $claims['ref']);
        $this->assertSame('a.projects.test', parse_url((string) $claims['iss'], PHP_URL_HOST));

        $bearer = ['Authorization' => 'Bearer '.$token];
        $this->call2(self::HOST_A, 'GET', '/auth/v1/user', [], $bearer)->assertOk()->assertJsonPath('user.email', $user->email);
        $this->call2(self::HOST_B, 'GET', '/auth/v1/user', [], $bearer)->assertUnauthorized();
    }

    public function test_a_token_is_refused_by_another_project_even_with_the_same_key_and_issuer(): void
    {
        // The worst case: B verifies with the very keyring of A and expects the same issuer.
        $this->giveKeyring($this->b, $this->keyringOf($this->a));
        $issuer = 'https://shared.projects.test/auth/v1';
        PlatformProject::query()->whereKey([$this->a->id, $this->b->id])->update(['jwt_issuer' => $issuer]);

        $user = $this->user();
        $token = $this->login(self::HOST_A, $user);
        $this->assertSame($issuer, $this->claims($token)['iss']);
        $this->assertSame($this->jwksOf(self::HOST_A), $this->jwksOf(self::HOST_B));

        $bearer = ['Authorization' => 'Bearer '.$token];
        $this->call2(self::HOST_A, 'GET', '/auth/v1/user', [], $bearer)->assertOk();
        $this->call2(self::HOST_B, 'GET', '/auth/v1/user', [], $bearer)->assertUnauthorized();

        // A token of that key without the claim is no better.
        $context = app(ProjectContext::class);
        $registry = app(ProjectRegistry::class);
        $claims = $this->claims($token);
        unset($claims['ref']);
        $unnamed = $context->run($registry->toProject($this->a->refresh()), fn (): string => app(Jwt::class)->encode($claims));

        $this->call2(self::HOST_B, 'GET', '/auth/v1/user', [], ['Authorization' => 'Bearer '.$unnamed])->assertUnauthorized();
        $this->call2(self::HOST_A, 'GET', '/auth/v1/user', [], ['Authorization' => 'Bearer '.$unnamed])->assertUnauthorized();
    }

    public function test_the_installation_keeps_the_tokens_it_issued_before_unless_told_otherwise(): void
    {
        $context = app(ProjectContext::class);
        $installation = app(ProjectRegistry::class)->findByRef($context->base()->ref);
        $claims = ['iss' => config('supabase-auth.jwt.issuer'), 'aud' => config('supabase-auth.jwt.audience', 'authenticated'), 'sub' => '1', 'exp' => now()->addHour()->getTimestamp()];

        // Issued in single mode: the keys of the database, no `ref`.
        config(['projects.mode' => 'single']);
        $old = app(Jwt::class)->encode($claims);
        $this->assertNotNull(app(Jwt::class)->decode($old));
        config(['projects.mode' => 'registry']);

        $this->assertNotNull($installation);
        $this->assertNotNull($context->run($installation, fn (): ?array => app(Jwt::class)->decode($old)));
        $this->assertNull($context->run(app(ProjectRegistry::class)->toProject($this->b), fn (): ?array => app(Jwt::class)->decode($old)));

        config(['projects.auth.installation_requires_ref' => true]);
        $this->assertNull($context->run($installation, fn (): ?array => app(Jwt::class)->decode($old)));
    }

    public function test_a_rotation_changes_the_keys_of_one_project_only(): void
    {
        $user = $this->user();
        $before = $this->login(self::HOST_A, $user);
        $kidsB = $this->jwksOf(self::HOST_B);
        [$first] = $this->jwksOf(self::HOST_A);

        $context = app(ProjectContext::class);
        $project = app(ProjectRegistry::class)->toProject($this->a);
        $rotated = $context->run($project, fn (): SigningKey => app(KeyManager::class)->rotate());

        $this->assertNotSame($first, $rotated->id);
        $this->assertSame([$rotated->id, $first], $this->jwksOf(self::HOST_A), 'the previous key stays published');
        $this->assertSame($kidsB, $this->jwksOf(self::HOST_B));
        $this->assertSame(0, SigningKey::query()->count());

        // Signed before the rotation: still verified by the previous key.
        $this->call2(self::HOST_A, 'GET', '/auth/v1/user', [], ['Authorization' => 'Bearer '.$before])->assertOk();

        $after = $this->login(self::HOST_A, $user);
        $header = json_decode((string) base64_decode(strtr(explode('.', $after)[0], '-_', '+/')), true);
        $this->assertSame($rotated->id, $header['kid']);

        // A second rotation retires the first key: its tokens end there.
        $context->run($project, fn (): SigningKey => app(KeyManager::class)->rotate());
        $this->assertNotContains($first, $this->jwksOf(self::HOST_A));
        $this->call2(self::HOST_A, 'GET', '/auth/v1/user', [], ['Authorization' => 'Bearer '.$before])->assertUnauthorized();
        $this->call2(self::HOST_A, 'GET', '/auth/v1/user', [], ['Authorization' => 'Bearer '.$after])->assertOk();
    }

    public function test_a_publishable_key_only_counts_in_its_project(): void
    {
        [$record, $key] = app(ProjectApiKeys::class)->create($this->a->id, ProjectApiKey::PUBLISHABLE, 'web');
        [, $secret] = app(ProjectApiKeys::class)->create($this->a->id, ProjectApiKey::SECRET, 'server');

        $this->assertStringStartsWith('sl_pk_', $key);
        $this->assertStringStartsWith('sl_sk_', $secret);
        $this->assertDatabaseMissing('project_api_keys', ['hash' => $key], 'platform');
        $this->assertSame(hash('sha256', $key), $record->hash);

        $this->call2(self::HOST_A, 'GET', '/up', [], ['apikey' => $key])->assertOk();
        $this->call2(self::HOST_A, 'GET', '/up', [], ['Authorization' => 'Bearer '.$secret])->assertOk();
        $this->assertNotNull($record->refresh()->last_used_at);

        foreach ([$key, $secret] as $foreign) {
            $this->call2(self::HOST_B, 'GET', '/up', [], ['apikey' => $foreign])
                ->assertUnauthorized()
                ->assertJsonPath('code', 'invalid_api_key');
        }

        // A key that is almost right, and a value that is not a project key at all.
        $this->call2(self::HOST_A, 'GET', '/up', [], ['apikey' => substr($key, 0, -1).'_'])->assertUnauthorized();
        $this->call2(self::HOST_A, 'GET', '/up', [], ['apikey' => 'sl_pk_short'])->assertUnauthorized();
        $this->call2(self::HOST_A, 'GET', '/up', [], ['apikey' => 'an-old-anon-key'])->assertOk();
        $this->call2(self::HOST_A, 'GET', '/up')->assertOk();
    }

    public function test_a_revoked_or_expired_key_is_refused_and_a_key_can_be_required(): void
    {
        $this->assertSame(0, Artisan::call('projects:key:create', ['ref' => $this->a->ref, 'name' => 'web']));
        preg_match('/sl_pk_[A-Za-z0-9]{40}/', Artisan::output(), $matches);
        $key = $matches[0];
        $record = ProjectApiKey::query()->where('project_id', $this->a->id)->firstOrFail();

        $this->call2(self::HOST_A, 'GET', '/up', [], ['apikey' => $key])->assertOk();

        config(['projects.api_keys.required' => true]);
        $this->call2(self::HOST_A, 'GET', '/up')->assertUnauthorized()->assertJsonPath('code', 'api_key_required');
        $this->call2(self::HOST_A, 'GET', '/up', [], ['apikey' => $key])->assertOk();
        config(['projects.api_keys.required' => false]);

        $record->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->call2(self::HOST_A, 'GET', '/up', [], ['apikey' => $key])->assertUnauthorized();
        $record->forceFill(['expires_at' => null])->save();

        $this->assertSame(0, Artisan::call('projects:key:list', ['ref' => $this->a->ref]));
        $this->assertStringContainsString($record->prefix, Artisan::output());
        $this->assertStringNotContainsString($key, Artisan::output());

        $this->assertSame(0, Artisan::call('projects:key:revoke', ['prefix' => $record->prefix]));
        $this->call2(self::HOST_A, 'GET', '/up', [], ['apikey' => $key])->assertUnauthorized()->assertJsonPath('code', 'invalid_api_key');
    }

    public function test_single_mode_ignores_project_keys_and_adds_no_claim(): void
    {
        [, $key] = app(ProjectApiKeys::class)->create($this->a->id, ProjectApiKey::PUBLISHABLE, 'web');
        config(['projects.mode' => 'single']);

        $this->call2('localhost', 'GET', '/up', [], ['apikey' => 'sl_pk_nothing'])->assertOk();
        $this->call2('localhost', 'GET', '/up', [], ['apikey' => $key])->assertOk();

        $token = $this->login('localhost', $this->user());
        $this->assertArrayNotHasKey('ref', $this->claims($token));
        $this->assertSame(1, SigningKey::query()->where('status', SigningKey::CURRENT)->count());
    }

    public function test_the_code_sent_by_text_message_after_the_response_is_sent_inside_the_project(): void
    {
        config(['supabase-auth.sms.enabled' => true]);

        $seen = [];
        $this->app->instance(SmsSender::class, new class($seen) implements SmsSender
        {
            /** @param list<array{string, string, mixed}> $seen */
            public function __construct(private array &$seen) {}

            public function send(string $phone, string $message): void
            {
                $this->seen[] = [$phone, app(ProjectContext::class)->current()->ref, config('supabase-auth.jwt.ref')];
            }
        });

        $user = $this->user();
        $user->forceFill(['phone' => '+33612345678', 'phone_verified_at' => now()])->saveQuietly();

        $this->call2(self::HOST_A, 'POST', '/auth/v1/otp', ['phone' => '+33 6 12 34 56 78'])->assertOk();

        $this->assertSame([['+33612345678', $this->a->ref, $this->a->ref]], $seen);
        $this->assertSame(0, app(ProjectContext::class)->depth(), 'the project is left once the code is sent');
        $this->assertDatabaseHas('auth_audit_log', ['event' => 'sms_otp_sent', 'user_id' => $user->id]);

        // The next request, for another project, does not send it again there.
        $this->call2(self::HOST_B, 'GET', '/up')->assertOk();
        $this->assertCount(1, $seen);
    }
}
