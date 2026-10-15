<?php

namespace Tests\Feature\Auth;

use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Models\AuditLog;
use SupabaseLaravel\Auth\Models\AuthSession;

/**
 * auth_sessions: one row per login, listed and revocable per device,
 * expiring on inactivity or at the end of its maximum lifetime.
 */
class DeviceSessionsTest extends AuthTestCase
{
    public function test_a_browser_login_opens_a_device_session_at_aal1(): void
    {
        $user = $this->makeUser();
        $device = ['jar' => [], 'user_agent' => 'Mozilla/5.0 (Laptop)'];
        $device = $this->browserLogin($user, $device);

        $session = AuthSession::query()->where('user_id', $user->id)->sole();
        $this->assertSame(AuthSession::KIND_BROWSER, $session->kind);
        $this->assertSame(AuthSession::AAL1, $session->aal);
        $this->assertSame('Mozilla/5.0 (Laptop)', $session->user_agent);
        $this->assertSame('127.0.0.1', $session->ip);
        $this->assertSame(120, $session->idle_timeout_minutes, 'users.session_normal drives the idle timeout');
        $this->assertNotNull($session->expires_at);
        $this->assertNull($session->revoked_at);

        $this->send($device, 'GET', '/auth/v1/sessions')
            ->assertOk()
            ->assertJsonCount(1, 'sessions')
            ->assertJsonPath('sessions.0.id', $session->id)
            ->assertJsonPath('sessions.0.current', true)
            ->assertJsonPath('sessions.0.aal', 'aal1');

        $this->send($device, 'GET', '/auth/v1/user')
            ->assertOk()
            ->assertJsonPath('session_id', $session->id)
            ->assertJsonPath('aal', 'aal1')
            ->assertJsonPath('user.email', $user->email);

        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'login', 'session_id' => $session->id]);
    }

    public function test_remember_me_uses_the_extended_lifetime(): void
    {
        $user = $this->makeUser();
        $this->browserLogin($user, null, true);

        $this->assertSame(420, AuthSession::query()->where('user_id', $user->id)->sole()->idle_timeout_minutes);
    }

    public function test_revoking_a_device_kills_that_session_only(): void
    {
        $user = $this->makeUser();
        $laptop = $this->browserLogin($user);
        $phone = $this->browserLogin($user);

        $sessions = $this->send($laptop, 'GET', '/auth/v1/sessions')->assertOk()->assertJsonCount(2, 'sessions')->json('sessions');
        $other = collect($sessions)->firstWhere('current', false);

        $this->send($laptop, 'DELETE', '/auth/v1/sessions/'.$other['id'])->assertOk();

        // The phone is out, the laptop goes on.
        $this->send($phone, 'GET', '/api/user-menus')->assertStatus(401)->assertJsonPath('session_expired', true);
        $this->send($phone, 'GET', '/api/authenticate')->assertOk()->assertJsonPath('status', false);
        $this->send($laptop, 'GET', '/api/user-menus')->assertOk();
        $this->send($laptop, 'GET', '/auth/v1/sessions')->assertOk()->assertJsonCount(1, 'sessions');

        $this->assertSame('revoked_by_user', AuthSession::query()->find($other['id'])->revoked_reason);
    }

    public function test_a_device_of_another_user_cannot_be_revoked(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        $aliceDevice = $this->browserLogin($alice);
        $bobDevice = $this->browserLogin($bob);

        $bobSession = AuthSession::query()->where('user_id', $bob->id)->sole();

        $this->send($aliceDevice, 'DELETE', '/auth/v1/sessions/'.$bobSession->id)->assertStatus(404);
        $this->send($bobDevice, 'GET', '/api/user-menus')->assertOk();
    }

    public function test_an_idle_session_is_rejected(): void
    {
        // Shorter than the Laravel session (120 min) so the device session
        // is the one that says no.
        config(['supabase-auth.sessions.idle_from_user_lifetime' => false, 'supabase-auth.sessions.idle_timeout_minutes' => 60]);

        $user = $this->makeUser();
        $device = $this->browserLogin($user);

        $this->travel(59)->minutes();
        $this->send($device, 'GET', '/api/user-menus')->assertOk();

        // Activity above pushed last_seen_at: another 61 minutes of silence.
        $this->travel(61)->minutes();
        $this->send($device, 'GET', '/api/user-menus')
            ->assertStatus(401)
            ->assertJsonPath('session_expired', true);

        $session = AuthSession::query()->where('user_id', $user->id)->sole();
        $this->assertSame('expired', $session->revoked_reason);
        $this->assertDatabaseHas('auth_audit_log', ['session_id' => $session->id, 'event' => 'session_expired']);

        // Even a cookie that survived is useless now.
        $this->send($device, 'GET', '/api/user-menus')->assertStatus(401);
    }

    public function test_a_session_ends_at_its_maximum_lifetime_despite_activity(): void
    {
        config(['supabase-auth.sessions.max_lifetime_minutes' => 300]);

        $user = $this->makeUser();
        $device = $this->browserLogin($user);

        for ($i = 0; $i < 4; $i++) {
            $this->travel(60)->minutes();
            $this->send($device, 'GET', '/api/user-menus')->assertOk();
        }

        $this->travel(61)->minutes();
        $this->send($device, 'GET', '/api/user-menus')->assertStatus(401)->assertJsonPath('session_expired', true);
    }

    public function test_logout_scopes(): void
    {
        $user = $this->makeUser();
        $laptop = $this->browserLogin($user);
        $phone = $this->browserLogin($user);
        $tablet = $this->browserLogin($user);

        $this->send($laptop, 'POST', '/auth/v1/logout?scope=others')->assertOk()->assertJsonPath('revoked', 2);
        $this->send($laptop, 'GET', '/api/user-menus')->assertOk();
        $this->send($phone, 'GET', '/api/user-menus')->assertStatus(401);
        $this->send($tablet, 'GET', '/api/user-menus')->assertStatus(401);

        $phone = $this->browserLogin($user);
        $this->send($laptop, 'POST', '/auth/v1/logout', ['scope' => 'local'])->assertOk();
        $this->send($laptop, 'GET', '/api/user-menus')->assertStatus(401);
        $this->send($phone, 'GET', '/api/user-menus')->assertOk();

        $tablet = $this->browserLogin($user);
        $this->send($phone, 'POST', '/auth/v1/logout?scope=global')->assertOk();
        $this->send($phone, 'GET', '/api/user-menus')->assertStatus(401);
        $this->send($tablet, 'GET', '/api/user-menus')->assertStatus(401);

        $this->assertSame(0, AuthSession::query()->where('user_id', $user->id)->active()->count());
        $this->assertGreaterThanOrEqual(5, AuditLog::query()->where('user_id', $user->id)->whereIn('event', ['logout', 'session_revoked'])->count());
    }

    public function test_the_application_logout_revokes_the_device_session(): void
    {
        $user = $this->makeUser();
        $device = $this->browserLogin($user);

        $this->send($device, 'POST', '/api/logout')->assertOk();

        $session = AuthSession::query()->where('user_id', $user->id)->sole();
        $this->assertNotNull($session->revoked_at);
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'logout']);
    }

    public function test_the_email_code_elevates_the_session_to_aal2_and_a_new_login_starts_over(): void
    {
        $user = $this->makeUser('user', true);
        $device = $this->browserLogin($user);

        $this->send($device, 'GET', '/auth/v1/user')->assertOk()->assertJsonPath('aal', 'aal1')->assertJsonPath('mfa_required', true);
        $this->verifyEmailOtp($device, $user)->assertOk();
        $this->send($device, 'GET', '/auth/v1/user')->assertOk()->assertJsonPath('aal', 'aal2');

        $first = AuthSession::query()->where('user_id', $user->id)->sole();
        $this->assertSame('email', $first->aal_factor);
        $this->assertNotNull($first->verified_at);

        // Same browser, new login: a fresh aal1 session, the old one is gone.
        $this->travel(2)->minutes();
        $device = $this->browserLogin($user, $device);
        $this->send($device, 'GET', '/api/user-menus')->assertStatus(403)->assertJsonPath('otp_required', true);

        $this->assertNotNull($first->fresh()->revoked_at);
        $this->assertSame(AuthSession::AAL1, AuthSession::query()->where('user_id', $user->id)->active()->sole()->aal);
    }

    public function test_the_contract_attributes_are_set_on_the_request(): void
    {
        $user = $this->makeUser();
        $device = $this->browserLogin($user);

        $captured = [];
        $this->app['router']->get('/api/_contract', function (Request $request) use (&$captured) {
            $captured = [
                'session_id' => $request->attributes->get('auth.session_id'),
                'aal' => $request->attributes->get('auth.aal'),
            ];

            return response()->json($captured);
        })->middleware(['api', 'auth:sanctum']);

        $this->send($device, 'GET', '/api/_contract')->assertOk();

        $this->assertSame(AuthSession::query()->where('user_id', $user->id)->sole()->id, $captured['session_id']);
        $this->assertSame('aal1', $captured['aal']);
    }

    public function test_anonymous_requests_are_untouched(): void
    {
        $this->json('GET', '/api/settings', [], ['Origin' => self::SPA_ORIGIN])->assertOk();
        $this->assertSame(0, AuthSession::query()->count());
    }
}
