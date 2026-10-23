<?php

namespace Tests\Feature\Auth;

use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\RefreshToken;
use SupabaseLaravel\Auth\Models\SigningKey;
use SupabaseLaravel\Auth\Services\Jwt;
use SupabaseLaravel\Auth\Services\KeyManager;

/**
 * Non-browser clients: ES256 access tokens, rotating refresh tokens with
 * reuse detection, JWKS and key rotation.
 */
class TokenGrantTest extends AuthTestCase
{
    public function test_the_password_grant_issues_a_signed_access_token_and_a_refresh_token(): void
    {
        // expires_in is `exp - now()` at issue time: a second boundary between
        // the two reads made it 3599 (flaky).
        $this->freezeSecond();

        $user = $this->makeUser();
        $login = $this->tokenLogin($user);

        $this->assertSame('bearer', $login['response']['token_type']);
        $this->assertSame('aal1', $login['response']['aal']);
        $this->assertFalse($login['response']['mfa_required']);
        $this->assertSame($user->email, $login['response']['user']['email']);
        $this->assertSame(3600, $login['response']['expires_in']);

        [$header64] = explode('.', $login['token']);
        $header = json_decode(base64_decode(strtr($header64, '-_', '+/')), true);
        $this->assertSame('ES256', $header['alg']);

        $claims = app(Jwt::class)->decode($login['token']);
        $this->assertNotNull($claims, 'signature, issuer, audience and lifetime are valid');
        $this->assertSame((string) $user->id, $claims['sub']);
        $this->assertSame('authenticated', $claims['role']);
        $this->assertSame($user->email, $claims['email']);
        $this->assertSame('aal1', $claims['aal']);
        $this->assertSame(config('supabase-auth.jwt.issuer'), $claims['iss']);
        $this->assertSame('authenticated', $claims['aud']);
        $this->assertSame($claims['iat'] + 3600, $claims['exp']);

        $session = AuthSession::query()->where('user_id', $user->id)->sole();
        $this->assertSame($session->id, $claims['session_id']);
        $this->assertSame(AuthSession::KIND_TOKEN, $session->kind);
        $this->assertSame('phone', $session->device_name);

        // The JWKS publishes the key the token was signed with.
        $jwks = $this->getJson('/auth/v1/.well-known/jwks.json')->assertOk()->json('keys');
        $this->assertSame($header['kid'], $jwks[0]['kid']);
        $this->assertSame(['EC', 'P-256', 'ES256', 'sig'], [$jwks[0]['kty'], $jwks[0]['crv'], $jwks[0]['alg'], $jwks[0]['use']]);
        $this->assertArrayNotHasKey('d', $jwks[0]);

        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'token_issued']);
    }

    public function test_the_bearer_token_opens_the_api_and_a_tampered_one_does_not(): void
    {
        $user = $this->makeUser();
        $login = $this->tokenLogin($user);
        $device = $this->tokenDevice($login['token']);

        $this->send($device, 'GET', '/api/user-menus')->assertOk();
        $this->send($device, 'GET', '/auth/v1/user')->assertOk()->assertJsonPath('user.email', $user->email);

        [$h, $p, $s] = explode('.', $login['token']);
        $forgedPayload = rtrim(strtr(base64_encode(json_encode(array_merge(
            json_decode(base64_decode(strtr($p, '-_', '+/')), true),
            ['sub' => '1', 'role' => 'service_role']
        ))), '+/', '-_'), '=');

        $forged = $this->tokenDevice($h.'.'.$forgedPayload.'.'.$s);
        $this->send($forged, 'GET', '/api/user-menus')->assertStatus(401);

        $this->travel(61)->minutes();
        $this->send($device, 'GET', '/api/user-menus')->assertStatus(401);
    }

    public function test_wrong_credentials_are_refused_and_audited(): void
    {
        $user = $this->makeUser();

        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => $user->email, 'password' => 'nope'])
            ->assertStatus(400)
            ->assertJsonPath('code', 'invalid_grant');

        $this->json('POST', '/auth/v1/token?grant_type=client_credentials', [])
            ->assertStatus(400)
            ->assertJsonPath('code', 'unsupported_grant_type');

        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'login_failed']);
        $this->assertSame(0, AuthSession::query()->count());
    }

    public function test_a_blocked_or_unverified_account_gets_no_token(): void
    {
        $blocked = $this->makeUser();
        $blocked->forceFill(['is_blocked' => true])->save();
        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => $blocked->email, 'password' => self::PASSWORD])
            ->assertStatus(403)->assertJsonPath('code', 'user_blocked');

        $unverified = $this->makeUser();
        $unverified->forceFill(['email_verified_at' => null])->save();
        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => $unverified->email, 'password' => self::PASSWORD])
            ->assertStatus(403)->assertJsonPath('code', 'email_not_verified');
    }

    public function test_refreshing_rotates_the_refresh_token(): void
    {
        $user = $this->makeUser();
        $login = $this->tokenLogin($user);

        $this->travel(5)->minutes();
        $refreshed = $this->json('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $login['refresh']])
            ->assertOk()
            ->json();

        $this->assertNotSame($login['refresh'], $refreshed['refresh_token']);
        $this->assertNotSame($login['token'], $refreshed['access_token']);
        $refreshedDevice = $this->tokenDevice($refreshed['access_token']);
        $this->send($refreshedDevice, 'GET', '/api/user-menus')->assertOk();

        $this->assertSame(1, RefreshToken::query()->where('revoked', false)->count());
        $this->assertSame(1, RefreshToken::query()->where('user_id', $user->id)->whereNotNull('parent_id')->count());
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'token_refreshed']);
    }

    public function test_a_retry_inside_the_grace_window_gets_the_same_successor(): void
    {
        $user = $this->makeUser();
        $login = $this->tokenLogin($user);

        $first = $this->json('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $login['refresh']])->assertOk()->json();

        $this->travel(5)->seconds();
        $retry = $this->json('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $login['refresh']])->assertOk()->json();

        $this->assertSame($first['refresh_token'], $retry['refresh_token']);
        $this->assertTrue(AuthSession::query()->where('user_id', $user->id)->sole()->isUsable());
    }

    public function test_reusing_a_rotated_refresh_token_revokes_the_whole_session(): void
    {
        $user = $this->makeUser();
        $login = $this->tokenLogin($user);

        // The legitimate client rotates...
        $rotated = $this->json('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $login['refresh']])->assertOk()->json();

        // ...and 30 seconds later a thief replays the token the client no longer has.
        $this->travel(30)->seconds();
        $this->json('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $login['refresh']])
            ->assertStatus(401)
            ->assertJsonPath('code', 'invalid_grant');

        $session = AuthSession::query()->where('user_id', $user->id)->sole();
        $this->assertSame('refresh_token_reuse', $session->revoked_reason);
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'token_reuse_detected', 'session_id' => $session->id]);

        // Everything of that session is dead: the current refresh token and
        // the still-unexpired access tokens.
        $this->json('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $rotated['refresh_token']])->assertStatus(400);
        $rotatedDevice = $this->tokenDevice($rotated['access_token']);
        $this->send($rotatedDevice, 'GET', '/api/user-menus')->assertStatus(401);
        $originalDevice = $this->tokenDevice($login['token']);
        $this->send($originalDevice, 'GET', '/api/user-menus')->assertStatus(401);

        // The user can still log in again.
        $this->tokenLogin($user);
    }

    public function test_an_unknown_or_expired_refresh_token_is_refused(): void
    {
        $user = $this->makeUser();
        $login = $this->tokenLogin($user);

        $this->json('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => 'not-a-token'])->assertStatus(400);

        $this->travel(config('supabase-auth.refresh.ttl_minutes') + 1)->minutes();
        $this->json('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $login['refresh']])->assertStatus(400);
    }

    public function test_revoking_the_device_kills_its_tokens(): void
    {
        $user = $this->makeUser();
        $phone = $this->tokenDevice($this->tokenLogin($user, 'phone')['token']);
        $laptop = $this->browserLogin($user);

        $sessions = $this->send($laptop, 'GET', '/auth/v1/sessions')->assertOk()->assertJsonCount(2, 'sessions')->json('sessions');
        $phoneSession = collect($sessions)->firstWhere('kind', 'token');
        $this->assertSame('phone', $phoneSession['device_name']);

        $this->send($laptop, 'DELETE', '/auth/v1/sessions/'.$phoneSession['id'])->assertOk();

        $this->send($phone, 'GET', '/api/user-menus')->assertStatus(401);
        $this->send($laptop, 'GET', '/api/user-menus')->assertOk();
    }

    public function test_logout_with_a_bearer_token_revokes_only_that_session(): void
    {
        $user = $this->makeUser();
        $phone = $this->tokenDevice($this->tokenLogin($user, 'phone')['token']);
        $tablet = $this->tokenDevice($this->tokenLogin($user, 'tablet')['token']);

        $this->send($phone, 'POST', '/auth/v1/logout')->assertOk();

        $this->send($phone, 'GET', '/api/user-menus')->assertStatus(401);
        $this->send($tablet, 'GET', '/api/user-menus')->assertOk();
    }

    public function test_key_rotation_keeps_the_previous_key_verifying_until_the_next_rotation(): void
    {
        $user = $this->makeUser();
        $keys = app(KeyManager::class);

        $old = $this->tokenDevice($this->tokenLogin($user)['token']);
        $firstKid = $keys->current()->id;

        $this->artisan('supabase-auth:keys', ['action' => 'generate'])->assertSuccessful();
        $this->assertSame(2, count($this->getJson('/auth/v1/.well-known/jwks.json')->json('keys')), 'standby keys are published ahead');

        $this->artisan('supabase-auth:keys', ['action' => 'rotate'])->assertSuccessful();
        $this->assertSame(SigningKey::PREVIOUS, SigningKey::query()->find($firstKid)->status);

        $new = $this->tokenDevice($this->tokenLogin($user)['token']);
        $this->send($old, 'GET', '/api/user-menus')->assertOk();
        $this->send($new, 'GET', '/api/user-menus')->assertOk();

        $this->artisan('supabase-auth:keys', ['action' => 'rotate'])->assertSuccessful();
        $this->assertSame(SigningKey::RETIRED, SigningKey::query()->find($firstKid)->status);

        $this->send($old, 'GET', '/api/user-menus')->assertStatus(401);
        $this->send($new, 'GET', '/api/user-menus')->assertOk();

        $kids = collect($this->getJson('/auth/v1/.well-known/jwks.json')->json('keys'))->pluck('kid');
        $this->assertFalse($kids->contains($firstKid), 'retired keys leave the JWKS');
    }

    public function test_sanctum_personal_access_tokens_still_work(): void
    {
        $user = $this->makeUser();
        $pat = $this->tokenDevice($user->createToken('legacy-client')->plainTextToken);

        $this->send($pat, 'GET', '/api/user-menus')->assertOk();
    }
}
