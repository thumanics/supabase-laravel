<?php

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use App\Models\OAuthClient;
use App\Services\Tokens\AccessTokenScopes;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;

/**
 * RFC 8414 / RFC 9728 metadata, the WWW-Authenticate challenge of the MCP
 * endpoint and RFC 7591 dynamic registration (public clients only).
 */
class DiscoveryAndRegistrationTest extends OAuthTestCase
{
    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function registration(array $overrides = []): array
    {
        return $overrides + ['client_name' => 'Claude', 'redirect_uris' => ['https://claude.test/callback'], 'token_endpoint_auth_method' => 'none'];
    }

    public function test_the_authorization_server_metadata(): void
    {
        $issuer = rtrim((string) config('app.url'), '/');

        $this->getJson('/.well-known/oauth-authorization-server')->assertOk()
            ->assertJsonPath('issuer', $issuer)
            ->assertJsonPath('authorization_endpoint', $issuer.'/oauth/authorize')
            ->assertJsonPath('token_endpoint', $issuer.'/oauth/token')
            ->assertJsonPath('revocation_endpoint', $issuer.'/oauth/revoke')
            ->assertJsonPath('registration_endpoint', $issuer.'/oauth/register')
            ->assertJsonPath('response_types_supported', ['code'])
            ->assertJsonPath('grant_types_supported', ['authorization_code', 'refresh_token'])
            ->assertJsonPath('code_challenge_methods_supported', ['S256'])
            ->assertJsonPath('token_endpoint_auth_methods_supported', ['none', 'client_secret_basic', 'client_secret_post'])
            ->assertJsonFragment(['scopes_supported' => AccessTokenScopes::ALL])
            ->assertHeader('Access-Control-Allow-Origin', '*');
    }

    public function test_the_metadata_follows_the_registration_switch_and_the_configured_issuer(): void
    {
        config(['oauth.registration.enabled' => false, 'oauth.issuer' => 'https://api.example.test/']);

        $response = $this->getJson('/.well-known/oauth-authorization-server')->assertOk()->assertJsonPath('issuer', 'https://api.example.test');
        $this->assertArrayNotHasKey('registration_endpoint', $response->json());
    }

    public function test_the_protected_resource_metadata_names_the_mcp_endpoint(): void
    {
        foreach (['/.well-known/oauth-protected-resource', '/.well-known/oauth-protected-resource/api/mcp'] as $url) {
            $this->getJson($url)->assertOk()
                ->assertJsonPath('resource', rtrim((string) config('app.url'), '/').'/api/mcp')
                ->assertJsonPath('authorization_servers', [rtrim((string) config('app.url'), '/')])
                ->assertJsonPath('bearer_methods_supported', ['header'])
                ->assertJsonPath('scopes_supported.0', 'mcp');
        }

        $scopes = $this->getJson('/.well-known/oauth-protected-resource')->json('scopes_supported');
        $this->assertNotContains('studio:read', $scopes);
    }

    public function test_the_mcp_endpoint_points_unauthenticated_clients_at_the_metadata(): void
    {
        $challenge = 'Bearer resource_metadata="'.rtrim((string) config('app.url'), '/').'/.well-known/oauth-protected-resource"';

        $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])
            ->assertStatus(401)->assertHeader('WWW-Authenticate', $challenge);

        $response = $this->postJson('/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'], ['Authorization' => 'Bearer sl_oat_unknown']);
        $response->assertStatus(401);
        $this->assertStringStartsWith($challenge, (string) $response->headers->get('WWW-Authenticate'));
        $this->assertStringContainsString('error="invalid_token"', (string) $response->headers->get('WWW-Authenticate'));
    }

    public function test_the_preflight_of_the_public_endpoints_is_answered(): void
    {
        foreach (['/oauth/token', '/oauth/register', '/oauth/revoke', '/.well-known/oauth-authorization-server'] as $url) {
            $this->call('OPTIONS', $url, [], [], [], ['HTTP_ORIGIN' => 'https://web-client.test', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST'])
                ->assertStatus(204)->assertHeader('Access-Control-Allow-Origin', '*');
        }
    }

    public function test_a_public_client_registers_and_can_run_the_flow(): void
    {
        $response = $this->postJson('/oauth/register', $this->registration(['scope' => 'mcp rest:read']))->assertCreated()
            ->assertJsonPath('client_name', 'Claude')
            ->assertJsonPath('token_endpoint_auth_method', 'none')
            ->assertJsonPath('redirect_uris', ['https://claude.test/callback'])
            ->assertJsonPath('scope', 'mcp rest:read');
        $this->assertArrayNotHasKey('client_secret', $response->json());

        $client = OAuthClient::query()->findOrFail($response->json('client_id'));
        $this->assertSame('public', $client->type);
        $this->assertNull($client->secret_hash);
        $this->assertNull($client->created_by);
        $this->assertTrue($client->isDynamic());
        $this->assertTrue(Activity::query()->where('event', 'oauth.client_registered')->exists());

        $user = $this->makeUser('user');
        [$verifier, $challenge] = $this->pkce();
        $device = $this->browserLogin($user);
        $code = $this->allow($device, [
            'client_id' => $client->getKey(), 'redirect_uri' => 'https://claude.test/callback', 'response_type' => 'code',
            'scope' => 'mcp rest:read', 'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        ]);
        $token = $this->tokenRequest([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => 'https://claude.test/callback',
            'code_verifier' => $verifier, 'client_id' => $client->getKey(),
        ])->assertOk()->json('access_token');

        $this->mcp($token)->assertOk();
    }

    public function test_registration_without_a_scope_never_includes_an_administrator_scope(): void
    {
        $id = $this->postJson('/oauth/register', $this->registration())->assertCreated()->json('client_id');

        $scopes = OAuthClient::query()->findOrFail($id)->allowed_scopes;
        $this->assertContains('mcp', $scopes);
        $this->assertSame([], array_intersect($scopes, ['studio:read', 'studio:write']));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function refusedRegistrations(): array
    {
        return [
            'confidential client' => [['token_endpoint_auth_method' => 'client_secret_basic']],
            'http redirect' => [['redirect_uris' => ['http://claude.test/callback']]],
            'no redirect' => [['redirect_uris' => []]],
            'redirect not a list' => [['redirect_uris' => 'https://claude.test/callback']],
            'custom scheme' => [['redirect_uris' => ['myapp://callback']]],
            'javascript scheme' => [['redirect_uris' => ['javascript:alert(1)']]],
            'fragment' => [['redirect_uris' => ['https://claude.test/callback#frag']]],
            'wildcard' => [['redirect_uris' => ['https://*.claude.test/callback']]],
            'userinfo' => [['redirect_uris' => ['https://user@claude.test/callback']]],
            'one bad among good' => [['redirect_uris' => ['https://claude.test/callback', 'http://evil.test/cb']]],
            'too many' => [['redirect_uris' => ['https://a.test/1', 'https://a.test/2', 'https://a.test/3', 'https://a.test/4', 'https://a.test/5', 'https://a.test/6', 'https://a.test/7', 'https://a.test/8', 'https://a.test/9', 'https://a.test/10', 'https://a.test/11']]],
            'administrator scope' => [['scope' => 'mcp studio:read']],
            'unknown scope' => [['scope' => 'mcp root']],
            'implicit grant' => [['grant_types' => ['implicit']]],
            'password grant' => [['grant_types' => ['authorization_code', 'password']]],
            'client credentials only' => [['grant_types' => ['client_credentials']]],
            'token response type' => [['response_types' => ['token']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    #[DataProvider('refusedRegistrations')]
    public function test_unacceptable_registrations_are_refused(array $overrides): void
    {
        $response = $this->postJson('/oauth/register', $this->registration($overrides))->assertStatus(400);

        $this->assertContains($response->json('error'), ['invalid_redirect_uri', 'invalid_client_metadata']);
        $this->assertSame(0, OAuthClient::query()->count());
    }

    public function test_loopback_redirects_may_be_registered_over_http(): void
    {
        $this->postJson('/oauth/register', $this->registration(['redirect_uris' => ['http://127.0.0.1:8123/cb', 'http://localhost/cb', 'http://[::1]/cb']]))->assertCreated();
    }

    public function test_the_client_name_is_plain_text_and_bounded(): void
    {
        $id = $this->postJson('/oauth/register', $this->registration(['client_name' => '<b>Evil</b>'.str_repeat('x', 300)]))->assertCreated()->json('client_id');

        $name = OAuthClient::query()->findOrFail($id)->name;
        $this->assertStringNotContainsString('<', $name);
        $this->assertLessThanOrEqual(120, mb_strlen($name));
    }

    public function test_registration_is_off_when_disabled_by_configuration(): void
    {
        config(['oauth.registration.enabled' => false]);

        $this->postJson('/oauth/register', $this->registration())->assertStatus(404);
        $this->assertSame(0, OAuthClient::query()->count());
    }

    public function test_registration_is_rate_limited_and_capped(): void
    {
        config(['oauth.registration.rate_limit' => 2]);

        $this->postJson('/oauth/register', $this->registration())->assertCreated();
        $this->postJson('/oauth/register', $this->registration())->assertCreated();
        $this->postJson('/oauth/register', $this->registration())->assertStatus(429);

        config(['oauth.registration.rate_limit' => 100, 'oauth.registration.max_clients' => 2]);
        $this->postJson('/oauth/register', $this->registration())->assertStatus(429)->assertJsonPath('error', 'temporarily_unavailable');
    }
}
