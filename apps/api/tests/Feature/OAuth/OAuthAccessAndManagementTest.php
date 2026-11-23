<?php

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use App\Models\AccessToken;
use App\Models\OAuthClient;
use App\Models\OAuthRefreshToken;
use App\Services\Tokens\AccessTokens;
use App\Services\Tokens\AccessTokenScopes;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Activitylog\Models\Activity;

/**
 * OAuth tokens are access tokens (same enforcement, never beyond neverWithToken),
 * the /oauth routes refuse any token, and the screens (authorised applications,
 * Studio clients) manage grants and clients.
 */
class OAuthAccessAndManagementTest extends OAuthTestCase
{
    public function test_an_oauth_token_is_refused_on_a_route_no_token_reaches(): void
    {
        $admin = $this->makeUser('admin');
        $client = $this->makeClient(['allowed_scopes' => AccessTokenScopes::ALL]);
        $tokens = $this->obtainTokens($admin, $client, implode(' ', AccessTokenScopes::ALL));
        $this->assertSame(implode(' ', AccessTokenScopes::ALL), $tokens['scope']);
        $device = ['token' => $tokens['access_token']];

        // Never on what neverWithToken lists, nor on the token management.
        $this->send($device, 'POST', '/api/studio/sql', ['query' => 'select 1'])->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->send($device, 'GET', '/api/studio/vault')->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        $this->send($device, 'GET', '/api/access-tokens')->assertStatus(403);
        $this->send($device, 'POST', '/api/access-tokens', ['name' => 'child', 'expires_at' => now()->addDay()->toIso8601String(), 'scopes' => ['mcp']])->assertStatus(403);
        $this->send($device, 'GET', '/api/studio/oauth/clients')->assertStatus(403);
        $this->send($device, 'POST', '/api/studio/oauth/clients', [])->assertStatus(403);
        $this->send($device, 'GET', '/api/oauth/applications')->assertStatus(403);
        $this->send($device, 'GET', '/api/oauth/authorization')->assertStatus(403);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function oauthRoutes(): array
    {
        return [
            'authorize' => ['GET', '/oauth/authorize'],
            'token' => ['POST', '/oauth/token'],
            'revoke' => ['POST', '/oauth/revoke'],
            'register' => ['POST', '/oauth/register'],
            'metadata' => ['GET', '/.well-known/oauth-authorization-server'],
            'resource' => ['GET', '/.well-known/oauth-protected-resource'],
            'decision' => ['POST', '/api/oauth/authorize/decision'],
            'context' => ['GET', '/api/oauth/authorization'],
            'applications' => ['GET', '/api/oauth/applications'],
            'studio clients' => ['GET', '/api/studio/oauth/clients'],
        ];
    }

    #[DataProvider('oauthRoutes')]
    public function test_the_oauth_routes_refuse_every_token(string $method, string $uri): void
    {
        $admin = $this->makeUser('admin');
        $personal = $this->app->make(AccessTokens::class)->create($admin, 'all', AccessTokenScopes::ALL, now()->addDay())['plain'];
        $client = $this->makeClient();
        $oauth = $this->obtainTokens($admin, $client)['access_token'];

        foreach ([$personal, $oauth] as $plain) {
            $device = ['token' => $plain];
            $this->send($device, $method, $uri, [])->assertStatus(403)->assertJsonPath('error', 'insufficient_scope');
        }
    }

    public function test_an_oauth_token_is_listed_among_neither_personal_tokens_nor_counted_against_their_limit(): void
    {
        $user = $this->makeUser('user');
        $this->obtainTokens($user, $this->makeClient());
        $device = $this->browserLogin($user);

        $this->send($device, 'GET', '/api/access-tokens')->assertOk()->assertJsonCount(0, 'data');
        $this->assertSame(0, $this->app->make(AccessTokens::class)->activeCount($user));

        $oauthId = AccessToken::query()->firstOrFail()->id;
        $this->send($device, 'DELETE', '/api/access-tokens/'.$oauthId)->assertStatus(404);
    }

    public function test_the_authorised_applications_of_an_account_are_listed_and_revoked(): void
    {
        $user = $this->makeUser('user');
        $other = $this->makeUser('user');
        $client = $this->makeClient(['name' => 'Assistant']);
        $second = $this->makeClient(['name' => 'Notes']);
        $tokens = $this->obtainTokens($user, $client);
        $this->obtainTokens($user, $second, 'mcp');
        $otherTokens = $this->obtainTokens($other, $client);
        $device = $this->browserLogin($user);

        $list = $this->send($device, 'GET', '/api/oauth/applications')->assertOk();
        $this->assertSame(['Assistant', 'Notes'], array_column($list->json('data'), 'name'));
        $this->assertEqualsCanonicalizing(['mcp', 'rest:read'], $list->json('data.0.scopes'));
        $this->assertStringNotContainsString($tokens['access_token'], $list->getContent());
        $this->assertStringNotContainsString($tokens['refresh_token'], $list->getContent());

        $this->send($device, 'DELETE', '/api/oauth/applications/'.$client->getKey())->assertOk()->assertJsonPath('data.revoked', 2);

        $this->mcp($tokens['access_token'])->assertStatus(401);
        $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token'], 'client_id' => $client->getKey()])->assertStatus(400);
        // Neither the other application of this account nor the other account's grant moved.
        $this->assertSame(['Notes'], array_column($this->send($device, 'GET', '/api/oauth/applications')->json('data'), 'name'));
        $this->mcp($otherTokens['access_token'])->assertOk();
        $this->assertTrue(Activity::query()->where('event', 'oauth.application_revoked')->where('causer_id', $user->id)->exists());

        $this->send($device, 'DELETE', '/api/oauth/applications/'.Str::uuid())->assertStatus(404);
    }

    public function test_an_administrator_creates_a_confidential_client_and_sees_its_secret_once(): void
    {
        $admin = $this->makeUser('admin');
        $device = $this->browserLogin($admin);

        $created = $this->send($device, 'POST', '/api/studio/oauth/clients', [
            'name' => 'Backoffice', 'redirect_uris' => ['https://backoffice.test/cb'], 'allowed_scopes' => ['mcp', 'studio:read'],
        ])->assertCreated()->assertJsonPath('data.type', 'confidential')->assertJsonPath('data.dynamic', false);

        $secret = (string) $created->json('data.client_secret');
        $this->assertGreaterThanOrEqual(40, strlen($secret));
        $client = OAuthClient::query()->findOrFail($created->json('data.id'));
        $this->assertSame(hash('sha256', $secret), $client->secret_hash);
        $this->assertSame($admin->id, $client->created_by);
        $this->assertTrue(Activity::query()->where('event', 'oauth.client_created')->exists());
        foreach (Activity::query()->where('log_name', 'security')->get() as $activity) {
            $this->assertStringNotContainsString($secret, json_encode($activity->properties));
        }

        $list = $this->send($device, 'GET', '/api/studio/oauth/clients')->assertOk();
        $this->assertStringNotContainsString($secret, $list->getContent());
        $this->assertStringNotContainsString('secret_hash', $list->getContent());
        $this->assertSame($client->getKey(), $list->json('data.clients.0.id'));
    }

    public function test_the_creation_of_a_client_is_validated_and_reserved_to_administrators(): void
    {
        $admin = $this->makeUser('admin');
        $adminDevice = $this->browserLogin($admin);
        $ok = ['name' => 'Backoffice', 'redirect_uris' => ['https://backoffice.test/cb'], 'allowed_scopes' => ['mcp']];

        $this->send($adminDevice, 'POST', '/api/studio/oauth/clients', ['redirect_uris' => ['http://evil.test/cb']] + $ok)->assertStatus(422);
        $this->send($adminDevice, 'POST', '/api/studio/oauth/clients', ['redirect_uris' => []] + $ok)->assertStatus(422);
        $this->send($adminDevice, 'POST', '/api/studio/oauth/clients', ['allowed_scopes' => ['everything']] + $ok)->assertStatus(422);
        $this->send($adminDevice, 'POST', '/api/studio/oauth/clients', ['name' => ''] + $ok)->assertStatus(422);
        $this->assertSame(0, OAuthClient::query()->count());

        $member = $this->browserLogin($this->makeUser('user'));
        $this->send($member, 'POST', '/api/studio/oauth/clients', $ok)->assertStatus(403);
        $this->send($member, 'GET', '/api/studio/oauth/clients')->assertStatus(403);
        $this->assertSame(0, OAuthClient::query()->count());
    }

    public function test_revoking_a_client_revokes_everything_it_was_given(): void
    {
        $admin = $this->makeUser('admin');
        $one = $this->makeUser('user');
        $two = $this->makeUser('user');
        $client = $this->makeClient();
        $first = $this->obtainTokens($one, $client);
        $second = $this->obtainTokens($two, $client);
        $device = $this->browserLogin($admin);

        $this->send($device, 'DELETE', '/api/studio/oauth/clients/'.$client->getKey())->assertOk()->assertJsonPath('data.revoked', true);

        $this->assertNotNull($client->refresh()->revoked_at);
        $this->mcp($first['access_token'])->assertStatus(401);
        $this->mcp($second['access_token'])->assertStatus(401);
        $this->assertSame(0, OAuthRefreshToken::query()->whereNull('revoked_at')->count());
        $this->tokenRequest(['grant_type' => 'refresh_token', 'refresh_token' => $first['refresh_token'], 'client_id' => $client->getKey()])->assertStatus(401);
        [, $challenge] = $this->pkce();
        $this->get('/oauth/authorize?'.http_build_query($this->authorizeParams($client, $challenge)))->assertStatus(400);
        $this->assertTrue(Activity::query()->where('event', 'oauth.client_revoked')->exists());
    }

    public function test_the_same_token_row_serves_both_kinds_and_only_oauth_tokens_carry_a_client(): void
    {
        $user = $this->makeUser('user');
        $personal = $this->app->make(AccessTokens::class)->create($user, 'script', ['mcp'], now()->addDay());
        $this->assertTrue(AccessTokens::looksLikeToken($personal['plain']));
        $this->assertTrue(AccessTokens::looksLikeToken('sl_oat_abc'));
        $this->assertFalse(AccessTokens::looksLikeToken('sl_ort_abc'));
        $this->assertFalse(AccessTokens::looksLikeToken('eyJhbGciOi'));

        $oauth = $this->obtainTokens($user, $this->makeClient());

        $this->assertSame('personal', $personal['token']->refresh()->kind);
        $this->assertNull($personal['token']->oauth_client_id);
        $this->assertSame('oauth', AccessToken::query()->where('token_hash', hash('sha256', $oauth['access_token']))->firstOrFail()->kind);
        $this->mcp($personal['plain'])->assertOk();
    }
}
