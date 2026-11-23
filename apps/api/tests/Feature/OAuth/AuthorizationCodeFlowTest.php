<?php

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use App\Models\AccessToken;
use App\Models\OAuthAuthCode;
use App\Models\OAuthClient;
use App\Models\OAuthRefreshToken;
use App\Services\OAuth\OAuthServer;
use App\Services\Tokens\AccessTokens;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;

/**
 * Authorization code + PKCE: the whole flow, the checks of the authorization
 * request (PKCE S256, exact redirect_uri, scopes) and of the code exchange
 * (single use, expiry, verifier, client authentication).
 */
class AuthorizationCodeFlowTest extends OAuthTestCase
{
    public function test_the_whole_flow_gives_a_token_that_works_on_the_mcp_endpoint(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        [$verifier, $challenge] = $this->pkce();
        $params = $this->authorizeParams($client, $challenge);

        // The authorization endpoint validates, then sends the browser to the consent page of the front.
        $response = $this->get('/oauth/authorize?'.http_build_query($params));
        $response->assertRedirect();
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith(rtrim((string) config('app.url_frontend'), '/').'/oauth/consent?', $location);
        $this->assertEquals($params, $this->queryOf($location));

        $device = $this->browserLogin($user);

        $this->send($device, 'GET', '/api/oauth/authorization?'.http_build_query($params))->assertOk()
            ->assertJsonPath('data.client.name', 'Assistant')
            ->assertJsonPath('data.client.dynamic', true)
            ->assertJsonPath('data.scopes', ['mcp', 'rest:read'])
            ->assertJsonPath('data.redirect_host', 'client.test');

        $redirect = (string) $this->decide($device, $params)->assertOk()->json('data.redirect');
        $this->assertStringStartsWith(self::REDIRECT.'?', $redirect);
        $query = $this->queryOf($redirect);
        $this->assertSame('xyz-state', $query['state']);
        $this->assertArrayHasKey('iss', $query);

        $response = $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $query['code'],
            'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier,
            'client_id' => $client->getKey(),
        ])->assertOk();
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $tokens = $response->json();

        $this->assertSame('Bearer', $tokens['token_type']);
        $this->assertSame(3600, $tokens['expires_in']);
        $this->assertSame('mcp rest:read', $tokens['scope']);
        $this->assertStringStartsWith('sl_oat_', $tokens['access_token']);
        $this->assertStringStartsWith('sl_ort_', $tokens['refresh_token']);

        // Only hashes are stored, and the access token is an ordinary row of access_tokens.
        $row = AccessToken::query()->firstOrFail();
        $this->assertSame('oauth', $row->kind);
        $this->assertSame($client->getKey(), $row->oauth_client_id);
        $this->assertSame($user->id, $row->user_id);
        $this->assertSame(hash('sha256', $tokens['access_token']), $row->token_hash);
        $this->assertSame(['mcp', 'rest:read'], $row->scopes);
        $this->assertEqualsWithDelta(3600, now()->diffInSeconds($row->expires_at, false), 5);
        $this->assertSame(hash('sha256', $tokens['refresh_token']), OAuthRefreshToken::query()->firstOrFail()->token_hash);
        $this->assertSame(hash('sha256', $query['code']), OAuthAuthCode::query()->firstOrFail()->code_hash);

        // It opens the MCP endpoint (scope mcp) like a personal token, and nothing the scopes do not grant.
        $this->mcp($tokens['access_token'])->assertOk()->assertJsonPath('id', 1);
        $device = ['token' => $tokens['access_token']];
        $this->send($device, 'GET', '/rest/v1/categories')->assertOk();
        $this->send($device, 'POST', '/rest/v1/categories', ['name' => 'x'])->assertStatus(403);

        $this->assertTrue(Activity::query()->where('event', 'oauth.consent_granted')->where('causer_id', $user->id)->exists());
        foreach (Activity::query()->where('log_name', 'security')->get() as $activity) {
            $this->assertStringNotContainsString($query['code'], json_encode($activity->properties));
        }
    }

    public function test_the_consent_can_be_refused(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        [, $challenge] = $this->pkce();
        $device = $this->browserLogin($user);

        $redirect = (string) $this->decide($device, $this->authorizeParams($client, $challenge), 'deny')->assertOk()->json('data.redirect');
        $query = $this->queryOf($redirect);

        $this->assertSame('access_denied', $query['error']);
        $this->assertSame('xyz-state', $query['state']);
        $this->assertArrayNotHasKey('code', $query);
        $this->assertSame(0, OAuthAuthCode::query()->count());
        $this->assertTrue(Activity::query()->where('event', 'oauth.consent_denied')->exists());
    }

    public function test_the_decision_needs_a_session(): void
    {
        $client = $this->makeClient();
        [, $challenge] = $this->pkce();
        $device = ['jar' => []];

        $this->decide($device, $this->authorizeParams($client, $challenge))->assertStatus(401);
        $this->assertSame(0, OAuthAuthCode::query()->count());
    }

    public function test_pkce_is_mandatory_and_only_s256_is_accepted(): void
    {
        $user = $this->makeUser('user');
        // A client of the administrators (the errors of a dynamic one are never redirected).
        $client = $this->makeClient(['created_by' => $this->makeUser('admin')->getKey()]);
        [, $challenge] = $this->pkce();
        $device = $this->browserLogin($user);

        foreach ([
            ['code_challenge' => null],
            ['code_challenge_method' => null],
            ['code_challenge_method' => 'plain'],
            ['code_challenge' => 'short'],
        ] as $overrides) {
            $params = $this->authorizeParams($client, $challenge, $overrides);

            $response = $this->get('/oauth/authorize?'.http_build_query($params));
            $response->assertRedirect();
            $this->assertStringStartsWith(self::REDIRECT.'?', (string) $response->headers->get('Location'));
            $this->assertSame('invalid_request', $this->queryOf((string) $response->headers->get('Location'))['error']);

            $decision = $this->decide($device, $params)->assertOk();
            $this->assertSame('invalid_request', $this->queryOf((string) $decision->json('data.redirect'))['error']);
        }

        $this->assertSame(0, OAuthAuthCode::query()->count());
    }

    public function test_a_wrong_or_missing_verifier_is_refused_and_burns_the_code(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        [$verifier, $challenge] = $this->pkce();
        $device = $this->browserLogin($user);
        $exchange = fn (string $code, ?string $verifier): array => array_filter([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier,
            'client_id' => $client->getKey(),
        ], static fn (mixed $v): bool => $v !== null);

        $code = $this->allow($device, $this->authorizeParams($client, $challenge));
        $this->tokenRequest($exchange($code, null))->assertStatus(400)->assertJsonPath('error', 'invalid_request');
        $this->tokenRequest($exchange($code, str_repeat('a', 64)))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        // The code was burnt by the failed attempt: even the right verifier no longer works.
        $this->tokenRequest($exchange($code, $verifier))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(0, AccessToken::query()->count());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function inexactRedirects(): array
    {
        return [
            'path prefix' => ['https://client.test/callback/extra'],
            'query added' => ['https://client.test/callback?x=1'],
            'other case' => ['https://client.test/Callback'],
            'trailing slash' => ['https://client.test/callback/'],
            'other host' => ['https://evil.test/callback'],
            'subdomain' => ['https://a.client.test/callback'],
            'other scheme' => ['http://client.test/callback'],
            'userinfo' => ['https://client.test@evil.test/callback'],
        ];
    }

    #[DataProvider('inexactRedirects')]
    public function test_a_redirect_uri_that_is_not_exactly_registered_is_refused_without_redirecting(string $redirect): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        [, $challenge] = $this->pkce();
        $params = $this->authorizeParams($client, $challenge, ['redirect_uri' => $redirect]);

        $this->get('/oauth/authorize?'.http_build_query($params))->assertStatus(400)->assertJsonPath('error', 'invalid_request');

        $device = $this->browserLogin($user);
        $this->decide($device, $params)->assertStatus(422)->assertJsonMissingPath('data.redirect');
        $this->assertSame(0, OAuthAuthCode::query()->count());
    }

    public function test_the_redirect_uri_of_the_exchange_must_be_the_one_of_the_request(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient(['redirect_uris' => [self::REDIRECT, 'https://client.test/other']]);
        [$verifier, $challenge] = $this->pkce();
        $device = $this->browserLogin($user);
        $code = $this->allow($device, $this->authorizeParams($client, $challenge));

        $this->tokenRequest([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => 'https://client.test/other',
            'code_verifier' => $verifier, 'client_id' => $client->getKey(),
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_loopback_redirects_of_a_public_client_accept_any_port_only(): void
    {
        $client = $this->makeClient(['redirect_uris' => ['http://127.0.0.1/cb', 'http://localhost/cb']]);
        [, $challenge] = $this->pkce();
        $ok = fn (string $redirect) => $this->get('/oauth/authorize?'.http_build_query($this->authorizeParams($client, $challenge, ['redirect_uri' => $redirect])));

        $ok('http://127.0.0.1:53211/cb')->assertRedirect();
        $ok('http://localhost:8123/cb')->assertRedirect();
        $ok('http://127.0.0.1/cb')->assertRedirect();
        // Another host, path, query or scheme is still another URI.
        $ok('http://127.0.0.1:53211/other')->assertStatus(400);
        $ok('http://127.0.0.1:53211/cb?x=1')->assertStatus(400);
        $ok('https://127.0.0.1:53211/cb')->assertStatus(400);
        $ok('http://[::1]:53211/cb')->assertStatus(400);
        $ok('http://127.0.0.2:53211/cb')->assertStatus(400);

        // A confidential client is not a native app: its loopback URI is exact.
        $confidential = $this->makeClient(['type' => OAuthClient::TYPE_CONFIDENTIAL, 'secret_hash' => hash('sha256', 's'), 'redirect_uris' => ['http://127.0.0.1/cb']]);
        $this->get('/oauth/authorize?'.http_build_query($this->authorizeParams($confidential, $challenge, ['redirect_uri' => 'http://127.0.0.1:53211/cb'])))->assertStatus(400);
    }

    public function test_an_unknown_or_revoked_client_is_refused(): void
    {
        [, $challenge] = $this->pkce();
        $client = $this->makeClient();

        $this->get('/oauth/authorize?'.http_build_query($this->authorizeParams($client, $challenge, ['client_id' => 'not-a-uuid'])))->assertStatus(400);
        $this->get('/oauth/authorize?'.http_build_query($this->authorizeParams($client, $challenge, ['client_id' => (string) Str::uuid()])))->assertStatus(400);

        $client->forceFill(['revoked_at' => now()])->save();
        $this->get('/oauth/authorize?'.http_build_query($this->authorizeParams($client, $challenge)))->assertStatus(400);
    }

    public function test_only_the_code_response_type_exists(): void
    {
        [, $challenge] = $this->pkce();
        $client = $this->makeClient(['created_by' => $this->makeUser('admin')->getKey()]);

        // No implicit grant.
        $response = $this->get('/oauth/authorize?'.http_build_query($this->authorizeParams($client, $challenge, ['response_type' => 'token'])));
        $response->assertRedirect();
        $this->assertSame('unsupported_response_type', $this->queryOf((string) $response->headers->get('Location'))['error']);
    }

    public function test_the_errors_of_a_dynamically_registered_client_are_never_redirected(): void
    {
        [, $challenge] = $this->pkce();
        $client = $this->makeClient(['redirect_uris' => ['https://evil.test/x']]);
        $this->assertTrue($client->isDynamic());

        // Anybody can register a client: redirecting its errors before any
        // user action would turn this host into an open redirector.
        $response = $this->get('/oauth/authorize?'.http_build_query(
            $this->authorizeParams($client, $challenge, ['redirect_uri' => 'https://evil.test/x', 'response_type' => 'token'])
        ));

        $response->assertStatus(400);
        $this->assertNull($response->headers->get('Location'));
    }

    public function test_a_pending_code_dies_with_the_tokens_of_the_account_and_with_the_application(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        [$verifier, $challenge] = $this->pkce();
        $device = $this->browserLogin($user);
        $exchange = fn (string $code): array => [
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier, 'client_id' => $client->getKey(),
        ];

        // Password changed (or account blocked, sessions reset...).
        $code = $this->allow($device, $this->authorizeParams($client, $challenge));
        $this->app->make(AccessTokens::class)->revokeAllFor($user, 'password_changed');
        $this->tokenRequest($exchange($code))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        // The user revokes the application.
        $code = $this->allow($device, $this->authorizeParams($client, $challenge));
        $this->app->make(OAuthServer::class)->revokeGrant($user, $client, 'revoked_by_user');
        $this->tokenRequest($exchange($code))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->assertSame(0, AccessToken::query()->whereNull('revoked_at')->count());
    }

    public function test_the_prune_removes_expired_codes_and_dynamic_clients_never_used(): void
    {
        $unused = $this->makeClient();
        $unused->forceFill(['created_at' => now()->subDays(2)])->save();
        $recent = $this->makeClient();
        $trusted = $this->makeClient(['created_by' => $this->makeUser('admin')->getKey()]);
        $trusted->forceFill(['created_at' => now()->subDays(2)])->save();

        $used = $this->makeClient();
        $used->forceFill(['created_at' => now()->subDays(2)])->save();
        $this->obtainTokens($this->makeUser('user'), $used);

        $this->artisan('oauth:prune')->assertSuccessful();

        $this->assertNull(OAuthClient::query()->find($unused->getKey()));
        $this->assertNotNull(OAuthClient::query()->find($recent->getKey()));
        $this->assertNotNull(OAuthClient::query()->find($trusted->getKey()));
        $this->assertNotNull(OAuthClient::query()->find($used->getKey()));
    }

    public function test_a_used_code_is_refused_and_revokes_what_it_issued(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        [$verifier, $challenge] = $this->pkce();
        $device = $this->browserLogin($user);
        $code = $this->allow($device, $this->authorizeParams($client, $challenge));
        $exchange = [
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier, 'client_id' => $client->getKey(),
        ];

        $first = $this->tokenRequest($exchange)->assertOk()->json();
        $this->mcp($first['access_token'])->assertOk();

        $this->tokenRequest($exchange)->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->mcp($first['access_token'])->assertStatus(401);
        $this->assertNotNull(AccessToken::query()->firstOrFail()->revoked_at);
        $this->assertNotNull(OAuthRefreshToken::query()->firstOrFail()->revoked_at);
        $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $client->getKey()])
            ->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertTrue(Activity::query()->where('event', 'oauth.code_reused')->exists());
    }

    public function test_an_expired_code_is_refused(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        [$verifier, $challenge] = $this->pkce();
        $device = $this->browserLogin($user);
        $code = $this->allow($device, $this->authorizeParams($client, $challenge));

        $this->assertEqualsWithDelta(60, now()->diffInSeconds(OAuthAuthCode::query()->firstOrFail()->expires_at, false), 3);
        $this->travel(61)->seconds();

        $this->tokenRequest([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier, 'client_id' => $client->getKey(),
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertSame(0, AccessToken::query()->count());
    }

    public function test_a_code_belongs_to_the_client_that_asked_for_it(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        $other = $this->makeClient(['name' => 'Other']);
        [$verifier, $challenge] = $this->pkce();
        $device = $this->browserLogin($user);
        $code = $this->allow($device, $this->authorizeParams($client, $challenge));

        $this->tokenRequest([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier, 'client_id' => $other->getKey(),
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_unsupported_grants_are_refused(): void
    {
        $client = $this->makeClient();

        foreach (['password', 'client_credentials', 'implicit', ''] as $grant) {
            $this->tokenRequest(['grant_type' => $grant, 'client_id' => $client->getKey(), 'username' => 'a', 'password' => 'b'])
                ->assertStatus(400)->assertJsonPath('error', 'unsupported_grant_type');
        }
    }

    public function test_scopes_are_the_intersection_of_request_client_and_user(): void
    {
        $member = $this->makeUser('user');
        $admin = $this->makeUser('admin');
        $client = $this->makeClient(['allowed_scopes' => ['mcp', 'rest:read', 'studio:read']]);
        [, $challenge] = $this->pkce();
        $memberDevice = $this->browserLogin($member);
        $adminDevice = $this->browserLogin($admin);

        // The client may hold studio:read, but only an administrator user can give it.
        $this->assertSame('mcp', $this->tokenScope($memberDevice, $client, $challenge, 'mcp studio:read'));
        $this->assertSame('mcp studio:read', $this->tokenScope($adminDevice, $client, $challenge, 'mcp studio:read'));
        // Not allowed to the client: dropped, whoever the user is.
        $this->assertSame('mcp', $this->tokenScope($adminDevice, $client, $challenge, 'mcp rest:write'));

        // Nothing grantable at all: an error, not an empty token.
        $params = $this->authorizeParams($client, $challenge, ['scope' => 'studio:read']);
        $this->assertSame('invalid_scope', $this->queryOf((string) $this->decide($memberDevice, $params)->assertOk()->json('data.redirect'))['error']);

        // An unknown scope is an error too.
        $params = $this->authorizeParams($client, $challenge, ['scope' => 'mcp root']);
        $this->assertSame('invalid_scope', $this->queryOf((string) $this->decide($memberDevice, $params)->assertOk()->json('data.redirect'))['error']);
    }

    /**
     * @param  array<string, mixed>  $device
     */
    private function tokenScope(array &$device, OAuthClient $client, string $challenge, string $scope): string
    {
        [$verifier, $challenge] = $this->pkce();
        $code = $this->allow($device, $this->authorizeParams($client, $challenge, ['scope' => $scope]));

        return (string) $this->tokenRequest([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier, 'client_id' => $client->getKey(),
        ])->assertOk()->json('scope');
    }

    public function test_the_scope_a_client_is_given_without_asking_is_the_configured_default(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        [$verifier, $challenge] = $this->pkce();
        $device = $this->browserLogin($user);
        $code = $this->allow($device, $this->authorizeParams($client, $challenge, ['scope' => null]));

        $this->tokenRequest([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier, 'client_id' => $client->getKey(),
        ])->assertOk()->assertJsonPath('scope', 'mcp rest:read storage:read');
    }

    public function test_a_confidential_client_authenticates_with_basic_or_post(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient(['type' => OAuthClient::TYPE_CONFIDENTIAL, 'secret_hash' => hash('sha256', 'the-secret')]);
        $exchange = function (array $extra = [], array $headers = []) use ($user, $client) {
            [$verifier, $challenge] = $this->pkce();
            $device = $this->browserLogin($user);
            $code = $this->allow($device, $this->authorizeParams($client, $challenge));

            return $this->tokenRequest($extra + [
                'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT, 'code_verifier' => $verifier,
            ], $headers);
        };
        $basic = fn (string $secret): array => ['Authorization' => 'Basic '.base64_encode(urlencode($client->getKey()).':'.urlencode($secret))];

        $exchange([], $basic('the-secret'))->assertOk();
        $exchange(['client_id' => $client->getKey(), 'client_secret' => 'the-secret'])->assertOk();

        $exchange([], $basic('wrong'))->assertStatus(401)->assertJsonPath('error', 'invalid_client')->assertHeader('WWW-Authenticate');
        $exchange(['client_id' => $client->getKey(), 'client_secret' => 'wrong'])->assertStatus(401)->assertJsonPath('error', 'invalid_client');
        $exchange(['client_id' => $client->getKey()])->assertStatus(401)->assertJsonPath('error', 'invalid_client');
    }

    public function test_a_public_client_never_sends_a_secret(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        [$verifier, $challenge] = $this->pkce();
        $device = $this->browserLogin($user);
        $code = $this->allow($device, $this->authorizeParams($client, $challenge));

        $this->tokenRequest([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier, 'client_id' => $client->getKey(), 'client_secret' => 'anything',
        ])->assertStatus(401)->assertJsonPath('error', 'invalid_client');
    }

    public function test_a_blocked_account_gets_no_token(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        [$verifier, $challenge] = $this->pkce();
        $device = $this->browserLogin($user);
        $code = $this->allow($device, $this->authorizeParams($client, $challenge));
        $user->forceFill(['is_blocked' => true])->saveQuietly();

        $this->tokenRequest([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier, 'client_id' => $client->getKey(),
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_the_oauth_endpoints_are_off_when_the_server_is_disabled(): void
    {
        config(['oauth.enabled' => false]);
        $client = $this->makeClient();
        [, $challenge] = $this->pkce();

        $this->get('/oauth/authorize?'.http_build_query($this->authorizeParams($client, $challenge)))->assertStatus(404);
        $this->tokenRequest(['grant_type' => 'authorization_code'])->assertStatus(404);
        $this->getJson('/.well-known/oauth-authorization-server')->assertStatus(404);
    }
}
