<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use SupabaseLaravel\Auth\Models\Identity;
use SupabaseLaravel\Auth\Models\SsoProvider;
use SupabaseLaravel\Auth\Services\KeyManager;
use SupabaseLaravel\Auth\Services\Sso\OidcClient;

/**
 * Single sign-on with OpenID Connect against a fake identity provider:
 * its discovery document, keys and token endpoint are served by Http::fake
 * and its ID tokens are signed here with an RSA key made for the tests.
 */
class SsoOidcTest extends SsoTestCase
{
    private const ISSUER = 'https://idp.example.com';

    private const CLIENT = 'client-1';

    /** @var array{pem: string, jwk: array<string, string>}|null */
    private static ?array $idpKey = null;

    /** @var array{pem: string, jwk: array<string, string>}|null */
    private static ?array $otherKey = null;

    private SsoProvider $provider;

    /** The ID token the fake token endpoint answers with. */
    private string $idToken = '';

    protected function setUp(): void
    {
        parent::setUp();

        self::$idpKey ??= self::makeKey('key-1');
        self::$otherKey ??= self::makeKey('key-1');

        $this->provider = $this->makeProvider();

        Http::fake([
            self::ISSUER.'/.well-known/openid-configuration' => Http::response([
                'issuer' => self::ISSUER,
                'authorization_endpoint' => self::ISSUER.'/authorize',
                'token_endpoint' => self::ISSUER.'/token',
                'jwks_uri' => self::ISSUER.'/keys',
            ]),
            self::ISSUER.'/keys' => Http::response(['keys' => [self::$idpKey['jwk']]]),
            self::ISSUER.'/token' => fn () => Http::response(['access_token' => 'at', 'token_type' => 'Bearer', 'id_token' => $this->idToken]),
        ]);
    }

    public function test_an_existing_account_is_linked_then_recognised_by_its_subject(): void
    {
        $user = $this->account('ada@corp.example');

        $browser = ['jar' => []];
        $started = $this->start($browser, ['email' => 'Ada@Corp.Example']);

        $this->assertSame($this->provider->id, $started['response']->json('provider.id'));
        $this->assertStringStartsWith(self::ISSUER.'/authorize?', $started['url']);
        $this->assertSame('code', $started['query']['response_type']);
        $this->assertSame(self::CLIENT, $started['query']['client_id']);
        $this->assertSame(self::API.'/auth/v1/sso/callback', $started['query']['redirect_uri']);
        $this->assertSame('S256', $started['query']['code_challenge_method']);
        $this->assertSame('ada@corp.example', $started['query']['login_hint']);
        $this->assertStringContainsString('openid', $started['query']['scope']);

        $landing = $this->landing($this->comeBack($browser, $started, ['sub' => 'subject-1', 'email' => 'ada@corp.example']));
        $this->assertArrayNotHasKey('error', $landing);

        // The token endpoint got the secret, and the verifier of the challenge.
        Http::assertSent(fn (Request $request): bool => $request->url() === self::ISSUER.'/token'
            && $request['grant_type'] === 'authorization_code'
            && $request['code'] === 'authorization-code'
            && OidcClient::challenge((string) $request['code_verifier']) === $started['query']['code_challenge']
            && $request->hasHeader('Authorization', 'Basic '.base64_encode(self::CLIENT.':s3cret')));

        $this->send($browser, 'POST', '/auth/v1/sso/exchange', ['code' => $landing['code']])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('aal', 'aal1')
            ->assertJsonMissingPath('access_token');
        $this->send($browser, 'GET', '/auth/v1/user')->assertOk()->assertJsonPath('id', $user->id);

        $this->assertDatabaseHas('auth_identities', ['provider_id' => $this->provider->id, 'subject' => 'subject-1', 'user_id' => $user->id]);
        $this->assertDatabaseHas('auth_audit_log', ['event' => 'sso_signed_in', 'user_id' => $user->id]);

        // The address changed at the provider: the subject still opens the same account.
        $phone = ['jar' => []];
        $started = $this->start($phone, ['domain' => 'corp.example']);
        $landing = $this->landing($this->comeBack($phone, $started, ['sub' => 'subject-1', 'email' => 'ada.lovelace@corp.example']));

        $this->fromOutside($phone, 'POST', '/auth/v1/sso/exchange', ['code' => $landing['code']], json: true)
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.email', 'ada@corp.example')
            ->assertJsonStructure(['access_token', 'refresh_token']);

        $this->assertSame(1, Identity::query()->count());
        $this->assertSame(1, User::query()->whereIn('email', ['ada@corp.example', 'ada.lovelace@corp.example'])->count());
    }

    public function test_an_unknown_person_gets_an_account_only_when_the_provider_provisions(): void
    {
        $browser = ['jar' => []];
        $started = $this->start($browser);
        $landing = $this->landing($this->comeBack($browser, $started, ['sub' => 'subject-2', 'email' => 'grace@corp.example']));

        $this->assertSame('user_not_found', $landing['error']);
        $this->assertArrayNotHasKey('code', $landing);
        $this->assertDatabaseMissing('users', ['email' => 'grace@corp.example']);
        $this->assertDatabaseHas('auth_audit_log', ['event' => 'sso_failed']);

        $this->provider->update(['config' => ['auto_provision' => true] + $this->provider->config]);

        $started = $this->start($browser);
        $landing = $this->landing($this->comeBack($browser, $started, [
            'sub' => 'subject-2', 'email' => 'Grace@corp.example', 'given_name' => 'Grace', 'family_name' => 'Hopper',
        ]));

        $this->send($browser, 'POST', '/auth/v1/sso/exchange', ['code' => $landing['code']])
            ->assertOk()
            ->assertJsonPath('user.email', 'grace@corp.example')
            ->assertJsonPath('user.first_name', 'Grace')
            ->assertJsonPath('user.roles', ['user']);

        $created = User::query()->where('email', 'grace@corp.example')->firstOrFail();
        $this->assertNotNull($created->email_verified_at);
        $this->assertSame('Hopper', $created->last_name);
    }

    public function test_an_account_nobody_verified_is_taken_over_by_the_person_the_provider_names(): void
    {
        $user = $this->account('eve@corp.example');
        $user->forceFill(['email_verified_at' => null])->saveQuietly();
        $password = $user->password;
        // Whoever opened the account also left a passkey and a verified phone.
        $user->forceFill(['phone' => '+33600000001', 'phone_verified_at' => now()])->saveQuietly();
        DB::table('auth_webauthn_credentials')->insert([
            'id' => (string) Str::uuid(), 'user_id' => $user->id,
            'credential_id' => 'left-behind', 'public_key' => 'key', 'created_at' => now(), 'updated_at' => now(),
        ]);

        $browser = ['jar' => []];
        $started = $this->start($browser);
        $this->assertArrayHasKey('code', $this->landing($this->comeBack($browser, $started, ['sub' => 'subject-9', 'email' => 'eve@corp.example'])));

        $user->refresh();
        $this->assertNotNull($user->email_verified_at);
        $this->assertNotSame($password, $user->password, 'the password of whoever opened the account is gone');
        $this->assertNull($user->phone_verified_at, 'their phone no longer signs in');
        $this->assertDatabaseMissing('auth_webauthn_credentials', ['user_id' => $user->id]);
    }

    public function test_email_verified_does_not_vouch_for_a_user_name(): void
    {
        $this->account('ada@corp.example');
        $this->provider->update(['config' => ['email_claim' => 'preferred_username'] + $this->provider->config]);

        $browser = ['jar' => []];
        $started = $this->start($browser);
        $landing = $this->landing($this->comeBack($browser, $started, [
            'sub' => 'subject-7', 'email' => 'mallory@elsewhere.example', 'email_verified' => true, 'preferred_username' => 'ada@corp.example',
        ]));

        $this->assertSame('email_not_verified', $landing['error']);
        $this->assertSame(0, Identity::query()->count());
    }

    public function test_the_callback_only_answers_the_browser_that_started_and_only_once(): void
    {
        $this->account('ada@corp.example');

        $browser = ['jar' => []];
        $started = $this->start($browser);
        $this->idToken = $this->token(['nonce' => $started['query']['nonce'], 'sub' => 'subject-1', 'email' => 'ada@corp.example']);
        $uri = '/auth/v1/sso/callback?code=authorization-code&state=';

        $this->fromOutside($browser, 'GET', $uri.'forged')->assertStatus(400)->assertJsonPath('code', 'invalid_state');
        $this->fromOutside($browser, 'GET', '/auth/v1/sso/callback?code=authorization-code')->assertStatus(400);

        // Another browser: no cookie, or the cookie of its own sign-in.
        $this->fromOutside(['jar' => []], 'GET', $uri.$started['query']['state'])->assertStatus(400)->assertJsonPath('code', 'invalid_state');
        $other = ['jar' => []];
        $this->start($other);
        $this->fromOutside($other, 'GET', $uri.$started['query']['state'])->assertStatus(400);

        // The rightful browser is not locked out by those attempts.
        $landing = $this->landing($this->fromOutside($browser, 'GET', $uri.$started['query']['state']));
        $this->assertArrayHasKey('code', $landing);

        // A state is answered once.
        $this->fromOutside($browser, 'GET', $uri.$started['query']['state'])->assertStatus(400);
    }

    public function test_an_id_token_that_does_not_verify_opens_nothing(): void
    {
        $this->account('ada@corp.example');
        $good = ['sub' => 'subject-1', 'email' => 'ada@corp.example'];

        $cases = [
            'wrong nonce' => fn (array $claims): string => $this->token(['nonce' => 'another-nonce'] + $claims),
            'wrong audience' => fn (array $claims): string => $this->token(['aud' => 'another-client'] + $claims),
            'wrong issuer' => fn (array $claims): string => $this->token(['iss' => 'https://evil.example.com'] + $claims),
            'another authorized party' => fn (array $claims): string => $this->token(['aud' => [self::CLIENT, 'other'], 'azp' => 'other'] + $claims),
            'expired' => fn (array $claims): string => $this->token(['iat' => time() - 900, 'exp' => time() - 300] + $claims),
            'issued long ago' => fn (array $claims): string => $this->token(['iat' => time() - 7200, 'exp' => time() + 300] + $claims),
            'signed by another key' => fn (array $claims): string => $this->token($claims, self::$otherKey['pem'] ?? ''),
            'tampered' => function (array $claims): string {
                [$header, , $signature] = explode('.', $this->token($claims));

                return $header.'.'.KeyManager::base64url((string) json_encode(['email' => 'root@corp.example'] + $claims + $this->defaults())).'.'.$signature;
            },
            'not signed' => function (array $claims): string {
                return KeyManager::base64url((string) json_encode(['alg' => 'none', 'typ' => 'JWT'])).'.'.KeyManager::base64url((string) json_encode($claims + $this->defaults())).'.';
            },
            'signed with the client secret' => fn (array $claims): string => JWT::encode($claims + $this->defaults(), str_pad('s3cret', 32, '.'), 'HS256', 'key-1'),
        ];

        foreach ($cases as $name => $forge) {
            $browser = ['jar' => []];
            $started = $this->start($browser);
            $this->idToken = $forge(['nonce' => $started['query']['nonce']] + $good);

            $landing = $this->landing($this->fromOutside($browser, 'GET', '/auth/v1/sso/callback?code=authorization-code&state='.$started['query']['state']));

            $this->assertSame('invalid_id_token', $landing['error'] ?? null, $name);
            $this->assertArrayNotHasKey('code', $landing, $name);
        }

        $this->assertSame(0, Identity::query()->count());
        $this->assertDatabaseHas('auth_audit_log', ['event' => 'sso_failed']);
        $this->assertDatabaseMissing('auth_audit_log', ['event' => 'sso_signed_in']);
    }

    public function test_only_a_verified_address_of_the_domains_of_the_provider_signs_in(): void
    {
        $this->account('ada@corp.example');
        $this->account('mallory@elsewhere.example');

        $browser = ['jar' => []];

        $started = $this->start($browser);
        $landing = $this->landing($this->comeBack($browser, $started, ['sub' => 'subject-3', 'email' => 'mallory@elsewhere.example']));
        $this->assertSame('email_domain_not_allowed', $landing['error']);

        // A look-alike of the domain is another domain.
        $started = $this->start($browser);
        $landing = $this->landing($this->comeBack($browser, $started, ['sub' => 'subject-3', 'email' => 'ada@corp.example.evil.example']));
        $this->assertSame('email_domain_not_allowed', $landing['error']);

        $started = $this->start($browser);
        $landing = $this->landing($this->comeBack($browser, $started, ['sub' => 'subject-1', 'email' => 'ada@corp.example', 'email_verified' => false]));
        $this->assertSame('email_not_verified', $landing['error']);

        $this->assertSame(0, Identity::query()->count());

        // A provider that never sends the claim can be told not to expect it:
        // an address nobody vouches for still never opens an existing account...
        $this->provider->update(['config' => ['require_verified_email' => false, 'auto_provision' => true] + $this->provider->config]);

        $started = $this->start($browser);
        $landing = $this->landing($this->comeBack($browser, $started, ['sub' => 'subject-1', 'email' => 'ada@corp.example', 'email_verified' => null]));
        $this->assertSame('email_not_verified', $landing['error']);
        $this->assertArrayNotHasKey('code', $landing);
        $this->assertSame(0, Identity::query()->count());

        // ... it only gets a new account, whose address is left to verify.
        $started = $this->start($browser);
        $landing = $this->landing($this->comeBack($browser, $started, ['sub' => 'subject-9', 'email' => 'new@corp.example', 'email_verified' => null]));
        $this->assertArrayHasKey('code', $landing);
        $this->assertNull(User::query()->where('email', 'new@corp.example')->firstOrFail()->email_verified_at);
    }

    public function test_the_login_page_lists_only_the_providers_an_administrator_chose_to_show(): void
    {
        $browser = ['jar' => []];
        $this->send($browser, 'GET', '/auth/v1/sso/providers')->assertOk()->assertExactJson(['providers' => []]);

        $this->provider->update(['config' => ['show_on_login' => true] + $this->provider->config]);
        SsoProvider::query()->create(['type' => SsoProvider::TYPE_OIDC, 'name' => 'Hidden', 'domains' => ['hidden.example'], 'enabled' => true, 'config' => ['show_on_login' => false] + $this->provider->config]);
        SsoProvider::query()->create(['type' => SsoProvider::TYPE_OIDC, 'name' => 'Off', 'domains' => ['off.example'], 'enabled' => false, 'config' => $this->provider->config]);

        // The id and the name, nothing of the configuration.
        $this->send($browser, 'GET', '/auth/v1/sso/providers')->assertOk()
            ->assertExactJson(['providers' => [['id' => $this->provider->id, 'type' => 'oidc', 'name' => 'Corp IdP']]]);

        // The button starts the sign-in by the id of the provider, without an address.
        $started = $this->start($browser, ['provider_id' => $this->provider->id]);
        $this->assertStringStartsWith(self::ISSUER.'/authorize?', $started['url']);
        $this->assertArrayNotHasKey('login_hint', $started['query']);

        config(['supabase-auth.sso.enabled' => false]);
        $this->send($browser, 'GET', '/auth/v1/sso/providers')->assertOk()->assertExactJson(['providers' => []]);
    }

    public function test_the_claims_mapping_and_the_default_role_of_the_provider_shape_a_new_account(): void
    {
        Role::findOrCreate('editor', 'api');
        $this->provider->update(['config' => [
            'auto_provision' => true,
            'default_role' => 'editor',
            'claims' => ['first_name' => 'prenom', 'last_name' => 'nom'],
        ] + $this->provider->config]);

        $browser = ['jar' => []];
        $started = $this->start($browser);
        $landing = $this->landing($this->comeBack($browser, $started, [
            'sub' => 'subject-5', 'email' => 'lin@corp.example', 'prenom' => 'Lin', 'nom' => 'Clark', 'given_name' => 'Ignored', 'family_name' => 'Ignored',
        ]));

        $this->send($browser, 'POST', '/auth/v1/sso/exchange', ['code' => $landing['code']])->assertOk()
            ->assertJsonPath('user.first_name', 'Lin')
            ->assertJsonPath('user.roles', ['editor']);
        $this->assertSame('Clark', User::query()->where('email', 'lin@corp.example')->firstOrFail()->last_name);

        // A role of administrators written by hand in the row is never given.
        $this->provider->update(['config' => ['default_role' => 'admin'] + $this->provider->config]);
        $started = $this->start($browser);
        $this->landing($this->comeBack($browser, $started, ['sub' => 'subject-6', 'email' => 'eve@corp.example']));
        $eve = User::query()->where('email', 'eve@corp.example')->firstOrFail();
        $this->assertFalse($eve->hasRole('admin'));
        $this->assertTrue($eve->hasRole('user'));
    }

    public function test_an_unknown_key_id_refreshes_the_keys_of_the_provider_once_per_window(): void
    {
        $this->account('ada@corp.example');
        $browser = ['jar' => []];
        $keysFetched = fn (): int => Http::recorded(fn (Request $request): bool => $request->url() === self::ISSUER.'/keys')->count();

        $started = $this->start($browser);
        $this->assertArrayHasKey('code', $this->landing($this->comeBack($browser, $started, ['sub' => 'subject-1', 'email' => 'ada@corp.example'])));
        $this->assertSame(1, $keysFetched());

        // Tokens naming keys that do not exist: one fresh copy, then none until the window passes.
        foreach (['ghost-1', 'ghost-2', 'ghost-3'] as $kid) {
            $started = $this->start($browser);
            $this->idToken = JWT::encode(['nonce' => $started['query']['nonce'], 'sub' => 'subject-1', 'email' => 'ada@corp.example'] + $this->defaults(), (string) self::$otherKey['pem'], 'RS256', $kid);
            $landing = $this->landing($this->fromOutside($browser, 'GET', '/auth/v1/sso/callback?code=authorization-code&state='.$started['query']['state']));
            $this->assertSame('invalid_id_token', $landing['error']);
        }
        $this->assertSame(2, $keysFetched());

        $this->travel(2)->minutes();
        $started = $this->start($browser);
        $this->idToken = JWT::encode(['nonce' => $started['query']['nonce'], 'sub' => 'subject-1', 'email' => 'ada@corp.example'] + $this->defaults(), (string) self::$otherKey['pem'], 'RS256', 'ghost-4');
        $this->landing($this->fromOutside($browser, 'GET', '/auth/v1/sso/callback?code=authorization-code&state='.$started['query']['state']));
        $this->assertSame(3, $keysFetched());
    }

    public function test_a_blocked_account_is_refused(): void
    {
        $user = $this->account('ada@corp.example');
        $user->forceFill(['is_blocked' => true])->saveQuietly();

        $browser = ['jar' => []];
        $started = $this->start($browser);
        $landing = $this->landing($this->comeBack($browser, $started, ['sub' => 'subject-1', 'email' => 'ada@corp.example']));

        $this->assertSame('user_blocked', $landing['error']);
        $this->assertArrayNotHasKey('code', $landing);

        // Blocked between the callback and the exchange: refused there too.
        $user->forceFill(['is_blocked' => false])->saveQuietly();
        $started = $this->start($browser);
        $landing = $this->landing($this->comeBack($browser, $started, ['sub' => 'subject-1', 'email' => 'ada@corp.example']));
        $user->forceFill(['is_blocked' => true])->saveQuietly();

        $this->send($browser, 'POST', '/auth/v1/sso/exchange', ['code' => $landing['code']])->assertForbidden()->assertJsonPath('code', 'user_blocked');
    }

    public function test_the_browser_is_only_sent_back_to_an_allowed_url(): void
    {
        $this->account('ada@corp.example');
        $browser = ['jar' => []];

        foreach ([
            'https://evil.example.com/auth/sso',
            'http://localhost:4200.evil.example.com/',
            'http://localhost:4200@evil.example.com/',
            'http://evil.example.com\\@localhost:4200/',
            'https://localhost:4200/auth/sso',
            '//evil.example.com',
            'javascript:alert(1)',
        ] as $target) {
            $this->send($browser, 'POST', '/auth/v1/sso', ['email' => 'ada@corp.example', 'redirect_to' => $target])
                ->assertStatus(422)
                ->assertJsonPath('code', 'invalid_redirect');
        }

        $started = $this->start($browser, ['email' => 'ada@corp.example', 'redirect_to' => self::SPA_ORIGIN.'/welcome?from=sso']);
        $response = $this->comeBack($browser, $started, ['sub' => 'subject-1', 'email' => 'ada@corp.example']);

        $response->assertStatus(303);
        $this->assertStringStartsWith(self::SPA_ORIGIN.'/welcome?from=sso&code=', (string) $response->headers->get('Location'));
    }

    public function test_the_code_is_traded_once_and_only_by_the_browser_that_signed_in(): void
    {
        $user = $this->account('ada@corp.example');

        $browser = ['jar' => []];
        $started = $this->start($browser);
        $landing = $this->landing($this->comeBack($browser, $started, ['sub' => 'subject-1', 'email' => 'ada@corp.example']));

        // Somebody who was handed the link of the front end, code included.
        $victim = ['jar' => []];
        $this->send($victim, 'POST', '/auth/v1/sso/exchange', ['code' => $landing['code']])->assertUnauthorized()->assertJsonPath('code', 'invalid_code');
        $this->send($victim, 'GET', '/auth/v1/user')->assertUnauthorized();

        $this->send($browser, 'POST', '/auth/v1/sso/exchange', ['code' => 'not-the-code'])->assertUnauthorized();

        $cookie = $browser['jar']['sso_state'];
        $this->send($browser, 'POST', '/auth/v1/sso/exchange', ['code' => $landing['code']])->assertOk()->assertJsonPath('user.id', $user->id);
        $this->assertArrayNotHasKey('sso_state', $browser['jar'], 'the cookie is dropped with the code');

        $again = ['jar' => ['sso_state' => $cookie]];
        $this->send($again, 'POST', '/auth/v1/sso/exchange', ['code' => $landing['code']])->assertUnauthorized();
    }

    public function test_an_unknown_domain_and_a_disabled_provider_get_the_same_answer(): void
    {
        $browser = ['jar' => []];
        $unknown = $this->send($browser, 'POST', '/auth/v1/sso', ['email' => 'someone@unknown.example'])->assertNotFound()->json();

        $this->provider->update(['enabled' => false]);

        $this->assertSame($unknown, $this->send($browser, 'POST', '/auth/v1/sso', ['email' => 'ada@corp.example'])->assertNotFound()->json());
        $this->assertSame($unknown, $this->send($browser, 'POST', '/auth/v1/sso', ['provider_id' => $this->provider->id])->assertNotFound()->json());
        $this->assertSame('sso_provider_not_found', $unknown['code']);

        $this->send($browser, 'POST', '/auth/v1/sso', [])->assertStatus(422);
    }

    public function test_a_discovery_document_pointing_inside_the_network_is_not_followed(): void
    {
        $inside = SsoProvider::query()->create([
            'type' => 'oidc', 'name' => 'Inside', 'domains' => ['inside.example'], 'enabled' => true,
            'config' => ['issuer' => 'https://rebound.example.com'] + $this->provider->config,
        ]);

        Http::fake([
            'https://rebound.example.com/.well-known/openid-configuration' => Http::response([
                'issuer' => 'https://rebound.example.com',
                'authorization_endpoint' => 'https://rebound.example.com/authorize',
                'token_endpoint' => 'https://169.254.169.254/latest/meta-data',
                'jwks_uri' => 'https://rebound.example.com/keys',
            ]),
        ]);

        $browser = ['jar' => []];
        $this->send($browser, 'POST', '/auth/v1/sso', ['provider_id' => $inside->id])
            ->assertStatus(502)
            ->assertJsonPath('code', 'provider_misconfigured');

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), '169.254.169.254'));
    }

    public function test_everything_answers_404_while_the_feature_is_off(): void
    {
        config(['supabase-auth.sso.enabled' => false]);
        $browser = ['jar' => []];

        $this->send($browser, 'POST', '/auth/v1/sso', ['email' => 'ada@corp.example'])->assertNotFound()->assertJsonPath('code', 'disabled');
        $this->fromOutside($browser, 'GET', '/auth/v1/sso/callback?code=a&state=b')->assertNotFound()->assertJsonPath('code', 'disabled');
        $this->send($browser, 'POST', '/auth/v1/sso/exchange', ['code' => 'abc'])->assertNotFound()->assertJsonPath('code', 'disabled');
        $this->fromOutside($browser, 'POST', '/auth/v1/sso/saml/acs/'.$this->provider->id)->assertNotFound()->assertJsonPath('code', 'disabled');
        $this->fromOutside($browser, 'GET', '/auth/v1/sso/saml/metadata/'.$this->provider->id)->assertNotFound()->assertJsonPath('code', 'disabled');
    }

    public function test_a_start_with_a_pkce_challenge_ends_with_a_code_traded_with_its_verifier(): void
    {
        $user = $this->account('ada@corp.example');
        $verifier = KeyManager::base64url(random_bytes(48));
        $challenge = KeyManager::base64url(hash('sha256', $verifier, true));

        $browser = ['jar' => []];
        $started = $this->start($browser, ['email' => 'ada@corp.example', 'code_challenge' => $challenge, 'code_challenge_method' => 's256']);
        $this->assertDatabaseHas('auth_flow_states', ['authentication_method' => 'sso', 'user_id' => null]);

        $landing = $this->landing($this->comeBack($browser, $started, ['sub' => 'subject-1', 'email' => 'ada@corp.example']));
        $this->assertArrayHasKey('code', $landing);

        // The code of a PKCE flow is not one of /sso/exchange.
        $this->send($browser, 'POST', '/auth/v1/sso/exchange', ['code' => $landing['code']])->assertStatus(401);

        $this->json('POST', '/auth/v1/token?grant_type=pkce', ['auth_code' => $landing['code'], 'code_verifier' => $verifier])
            ->assertOk()
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonStructure(['access_token', 'refresh_token']);

        $this->assertDatabaseCount('auth_flow_states', 0);
    }

    /**
     * POST /auth/v1/sso from the front end; the cookie lands in the jar.
     *
     * @param  array<string, mixed>  $browser
     * @param  array<string, mixed>  $body
     * @return array{response: TestResponse, url: string, query: array<string, string>}
     */
    private function start(array &$browser, array $body = ['email' => 'ada@corp.example']): array
    {
        $response = $this->send($browser, 'POST', '/auth/v1/sso', $body)->assertOk();
        $url = (string) $response->json('url');

        $this->assertNotEmpty($browser['jar']['sso_state'] ?? null);

        return ['response' => $response, 'url' => $url, 'query' => $this->queryOf($url)];
    }

    /**
     * The provider authenticated the person and sends the browser back.
     *
     * @param  array<string, mixed>  $browser
     * @param  array{query: array<string, string>}  $started
     * @param  array<string, mixed>  $claims
     */
    private function comeBack(array $browser, array $started, array $claims): TestResponse
    {
        $this->idToken = $this->token(['nonce' => $started['query']['nonce']] + $claims);

        return $this->fromOutside($browser, 'GET', '/auth/v1/sso/callback?code=authorization-code&state='.$started['query']['state']);
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function token(array $claims, ?string $pem = null): string
    {
        $claims = array_filter($claims + $this->defaults(), fn (mixed $value): bool => $value !== null);

        return JWT::encode($claims, $pem ?? (self::$idpKey['pem'] ?? ''), 'RS256', 'key-1');
    }

    /**
     * @return array<string, mixed>
     */
    private function defaults(): array
    {
        return [
            'iss' => self::ISSUER,
            'aud' => self::CLIENT,
            'iat' => time(),
            'exp' => time() + 300,
            'email_verified' => true,
        ];
    }

    private function account(string $email): User
    {
        $user = $this->makeUser();
        $user->forceFill(['email' => $email])->saveQuietly();

        return $user;
    }

    private function makeProvider(): SsoProvider
    {
        return SsoProvider::query()->create([
            'type' => SsoProvider::TYPE_OIDC,
            'name' => 'Corp IdP',
            'domains' => ['corp.example'],
            'enabled' => true,
            'config' => [
                'auto_provision' => false,
                'issuer' => self::ISSUER,
                'client_id' => self::CLIENT,
                'client_secret' => Crypt::encryptString('s3cret'),
                'scopes' => 'openid email profile',
                'require_verified_email' => true,
                'email_claim' => 'email',
            ],
        ]);
    }

    /**
     * @return array{pem: string, jwk: array<string, string>}
     */
    private static function makeKey(string $kid): array
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertNotFalse($key, 'OpenSSL could not make a key (is OPENSSL_CONF set?)');
        openssl_pkey_export($key, $pem);
        $details = openssl_pkey_get_details($key);
        self::assertIsArray($details);

        return [
            'pem' => (string) $pem,
            'jwk' => [
                'kty' => 'RSA',
                'use' => 'sig',
                'kid' => $kid,
                'n' => KeyManager::base64url($details['rsa']['n']),
                'e' => KeyManager::base64url($details['rsa']['e']),
            ],
        ];
    }
}
