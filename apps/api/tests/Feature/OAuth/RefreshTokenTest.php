<?php

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use App\Models\AccessToken;
use App\Models\OAuthClient;
use App\Models\OAuthRefreshToken;
use Illuminate\Support\Facades\Hash;
use Spatie\Activitylog\Models\Activity;

/**
 * Rotating refresh tokens, reuse detection, revocation (RFC 7009) and the
 * revocations of the account (password change, block) reaching OAuth tokens.
 */
class RefreshTokenTest extends OAuthTestCase
{
    /**
     * @return array<string, string>
     */
    private function refresh(OAuthClient $client, string $token, array $extra = []): array
    {
        return $extra + ['grant_type' => 'refresh_token', 'refresh_token' => $token, 'client_id' => $client->getKey()];
    }

    public function test_a_refresh_token_is_rotated(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        $first = $this->obtainTokens($user, $client);

        $second = $this->tokenRequest($this->refresh($client, $first['refresh_token']))->assertOk()->json();

        $this->assertNotSame($first['refresh_token'], $second['refresh_token']);
        $this->assertNotSame($first['access_token'], $second['access_token']);
        $this->assertSame('mcp rest:read', $second['scope']);
        $this->mcp($second['access_token'])->assertOk();

        $old = OAuthRefreshToken::query()->where('token_hash', hash('sha256', $first['refresh_token']))->firstOrFail();
        $new = OAuthRefreshToken::query()->where('token_hash', hash('sha256', $second['refresh_token']))->firstOrFail();
        $this->assertSame($new->id, $old->replaced_by);
        $this->assertNotNull($old->revoked_at);
        $this->assertNull($new->revoked_at);
        $this->assertSame($old->family_id, $new->family_id);
        $this->assertEqualsWithDelta(30 * 86400, now()->diffInSeconds($new->expires_at, false), 5);

        // The chain goes on.
        $this->tokenRequest($this->refresh($client, $second['refresh_token']))->assertOk();
    }

    public function test_reusing_a_replaced_refresh_token_revokes_the_whole_family(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        $first = $this->obtainTokens($user, $client);
        $second = $this->tokenRequest($this->refresh($client, $first['refresh_token']))->assertOk()->json();
        $third = $this->tokenRequest($this->refresh($client, $second['refresh_token']))->assertOk()->json();
        $this->mcp($third['access_token'])->assertOk();

        // A copy of the first refresh token is shown again.
        $this->tokenRequest($this->refresh($client, $first['refresh_token']))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->assertSame(0, OAuthRefreshToken::query()->whereNull('revoked_at')->count());
        $this->assertSame(0, AccessToken::query()->whereNull('revoked_at')->count());
        $this->mcp($third['access_token'])->assertStatus(401);
        $this->mcp($second['access_token'])->assertStatus(401);
        $this->tokenRequest($this->refresh($client, $third['refresh_token']))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->assertTrue(Activity::query()->where('event', 'oauth.refresh_reused')->exists());
    }

    public function test_another_authorization_of_the_same_user_is_not_touched_by_a_reuse(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        $first = $this->obtainTokens($user, $client);
        $other = $this->obtainTokens($user, $client);
        $this->tokenRequest($this->refresh($client, $first['refresh_token']))->assertOk();

        $this->tokenRequest($this->refresh($client, $first['refresh_token']))->assertStatus(400);

        $this->mcp($other['access_token'])->assertOk();
        $this->tokenRequest($this->refresh($client, $other['refresh_token']))->assertOk();
    }

    public function test_a_refresh_token_cannot_widen_its_scopes_and_may_narrow_them(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        $first = $this->obtainTokens($user, $client);

        $this->tokenRequest($this->refresh($client, $first['refresh_token'], ['scope' => 'mcp storage:read']))->assertStatus(400)->assertJsonPath('error', 'invalid_scope');

        // The refused attempt did not consume the token.
        $this->tokenRequest($this->refresh($client, $first['refresh_token'], ['scope' => 'mcp']))->assertOk()->assertJsonPath('scope', 'mcp');
    }

    public function test_a_refresh_token_belongs_to_its_client_and_expires(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        $other = $this->makeClient(['name' => 'Other']);
        $first = $this->obtainTokens($user, $client);

        $this->tokenRequest($this->refresh($other, $first['refresh_token']))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $this->tokenRequest($this->refresh($client, 'sl_ort_unknown'))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');

        $this->travel(31)->days();
        $this->tokenRequest($this->refresh($client, $first['refresh_token']))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_the_access_token_is_short_lived(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        $tokens = $this->obtainTokens($user, $client);

        $this->travel(61)->minutes();

        $this->mcp($tokens['access_token'])->assertStatus(401);
        // The refresh token outlives it: a new access token is one request away.
        $fresh = $this->tokenRequest($this->refresh($client, $tokens['refresh_token']))->assertOk()->json();
        $this->mcp($fresh['access_token'])->assertOk();
    }

    public function test_a_password_change_revokes_the_oauth_tokens_and_refresh_tokens(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        $tokens = $this->obtainTokens($user, $client);
        $this->mcp($tokens['access_token'])->assertOk();

        $user->forceFill(['password' => Hash::make('An0ther-P@ssword!')])->save();

        $this->mcp($tokens['access_token'])->assertStatus(401);
        $this->assertSame('password_changed', AccessToken::query()->firstOrFail()->revoked_reason);
        $this->assertNotNull(OAuthRefreshToken::query()->firstOrFail()->revoked_at);
        $this->tokenRequest($this->refresh($client, $tokens['refresh_token']))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_blocking_the_account_revokes_the_oauth_tokens(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        $tokens = $this->obtainTokens($user, $client);

        $user->forceFill(['is_blocked' => true])->save();

        $this->assertNotNull(AccessToken::query()->firstOrFail()->revoked_at);
        $this->mcp($tokens['access_token'])->assertStatus(401);
        $this->tokenRequest($this->refresh($client, $tokens['refresh_token']))->assertStatus(400);
    }

    public function test_revoking_a_refresh_token_revokes_the_authorization(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        $tokens = $this->obtainTokens($user, $client);

        $this->post('/oauth/revoke', ['token' => $tokens['refresh_token'], 'client_id' => $client->getKey()])->assertOk();

        $this->assertSame('', $this->post('/oauth/revoke', ['token' => 'sl_ort_nothing', 'client_id' => $client->getKey()])->assertOk()->getContent());
        $this->mcp($tokens['access_token'])->assertStatus(401);
        $this->tokenRequest($this->refresh($client, $tokens['refresh_token']))->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
    }

    public function test_revoking_an_access_token(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        $tokens = $this->obtainTokens($user, $client);

        $this->post('/oauth/revoke', ['token' => $tokens['access_token'], 'token_type_hint' => 'access_token', 'client_id' => $client->getKey()])->assertOk();

        $this->mcp($tokens['access_token'])->assertStatus(401);
        // The refresh token is a separate credential and still gives a new access token.
        $this->tokenRequest($this->refresh($client, $tokens['refresh_token']))->assertOk();
    }

    public function test_a_client_cannot_revoke_the_tokens_of_another_client(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient();
        $other = $this->makeClient(['name' => 'Other']);
        $tokens = $this->obtainTokens($user, $client);

        $this->post('/oauth/revoke', ['token' => $tokens['access_token'], 'client_id' => $other->getKey()])->assertOk();
        $this->post('/oauth/revoke', ['token' => $tokens['refresh_token'], 'client_id' => $other->getKey()])->assertOk();

        $this->mcp($tokens['access_token'])->assertOk();
        $this->tokenRequest($this->refresh($client, $tokens['refresh_token']))->assertOk();
    }

    public function test_revocation_authenticates_a_confidential_client(): void
    {
        $user = $this->makeUser('user');
        $client = $this->makeClient(['type' => OAuthClient::TYPE_CONFIDENTIAL, 'secret_hash' => hash('sha256', 'the-secret')]);
        [$verifier, $challenge] = $this->pkce();
        $device = $this->browserLogin($user);
        $code = $this->allow($device, $this->authorizeParams($client, $challenge));
        $tokens = $this->tokenRequest([
            'grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier, 'client_id' => $client->getKey(), 'client_secret' => 'the-secret',
        ])->assertOk()->json();

        $this->post('/oauth/revoke', ['token' => $tokens['access_token'], 'client_id' => $client->getKey()], ['Accept' => 'application/json'])->assertStatus(401);
        $this->mcp($tokens['access_token'])->assertOk();

        $this->post('/oauth/revoke', ['token' => $tokens['access_token'], 'client_id' => $client->getKey(), 'client_secret' => 'the-secret'])->assertOk();
        $this->mcp($tokens['access_token'])->assertStatus(401);
    }
}
