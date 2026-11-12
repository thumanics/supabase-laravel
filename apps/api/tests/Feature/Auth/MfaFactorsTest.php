<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use BenBjurstrom\Otpz\Enums\OtpStatus;
use SupabaseLaravel\Auth\Models\AuditLog;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\MfaChallenge;
use SupabaseLaravel\Auth\Models\MfaFactor;
use SupabaseLaravel\Auth\Services\Totp;

/**
 * MFA factors: TOTP enrollment and verification, the e-mail factor,
 * recovery codes, unenrollment and the administrative reset. The phase
 * criterion: a password alone never yields an aal2 session.
 */
class MfaFactorsTest extends AuthTestCase
{
    public function test_totp_enrollment_returns_the_secret_once_and_needs_a_code_to_complete(): void
    {
        $user = $this->makeUser();
        $device = $this->browserLogin($user);

        $enrolled = $this->send($device, 'POST', '/auth/v1/factors', ['factor_type' => 'totp', 'friendly_name' => 'Authenticator'])
            ->assertCreated()
            ->assertJsonPath('type', 'totp')
            ->assertJsonPath('status', 'unverified')
            ->json();

        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $enrolled['totp']['secret']);
        $this->assertStringStartsWith('otpauth://totp/', $enrolled['totp']['uri']);
        $this->assertStringContainsString('secret='.$enrolled['totp']['secret'], $enrolled['totp']['uri']);
        $this->assertStringContainsString(rawurlencode($user->email), $enrolled['totp']['uri']);

        // The secret never comes back, and an unverified factor gates nothing.
        $listed = $this->send($device, 'GET', '/auth/v1/factors')->assertOk()->json('factors.0');
        $this->assertArrayNotHasKey('secret', $listed);
        $this->assertSame('unverified', $listed['status']);
        $this->send($device, 'GET', '/api/user-menus')->assertOk();

        $this->send($device, 'POST', '/auth/v1/factors/'.$enrolled['id'].'/verify', ['code' => '000000'])
            ->assertStatus(401)
            ->assertJsonPath('code', 'invalid_code');

        $this->send($device, 'POST', '/auth/v1/factors/'.$enrolled['id'].'/verify', ['code' => $this->codeFor($enrolled['totp']['secret'])])
            ->assertOk()
            ->assertJsonPath('aal', 'aal2')
            ->assertJsonPath('factor_id', $enrolled['id']);

        $this->assertSame('verified', MfaFactor::query()->find($enrolled['id'])->status);
        $this->send($device, 'GET', '/auth/v1/user')->assertOk()->assertJsonPath('aal', 'aal2')->assertJsonPath('mfa_required', true);
        $this->send($device, 'GET', '/api/user-menus')->assertOk();
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'mfa_verified']);
    }

    public function test_a_stolen_password_alone_cannot_open_an_aal2_session(): void
    {
        $user = $this->makeUser();
        $secret = $this->enrollTotp($user);
        $factorId = MfaFactor::query()->where('user_id', $user->id)->sole()->id;

        // The thief knows the password: a browser login and a token login.
        $thiefBrowser = $this->browserLogin($user);
        $thiefToken = $this->tokenLogin($user, 'thief');
        $thiefApi = $this->tokenDevice($thiefToken['token']);

        $this->assertSame('aal1', $thiefToken['response']['aal']);
        $this->assertTrue($thiefToken['response']['mfa_required']);

        foreach ([$thiefBrowser, $thiefApi] as $device) {
            $this->send($device, 'GET', '/api/user-menus')->assertStatus(403)->assertJsonPath('otp_required', true);
            $this->send($device, 'GET', '/api/documents')->assertStatus(403);
            $this->send($device, 'DELETE', '/auth/v1/factors/'.$factorId)->assertStatus(403)->assertJsonPath('aal_required', 'aal2');
            $this->send($device, 'POST', '/auth/v1/recovery-codes')->assertStatus(403);
            $this->send($device, 'GET', '/auth/v1/user')->assertOk()->assertJsonPath('aal', 'aal1');
        }
        $this->send($thiefBrowser, 'GET', '/api/authenticate')->assertOk()->assertJsonPath('otp_pending', true)->assertJsonPath('menu', null);

        // Guessing: a challenge allows three attempts, then dies.
        $challenge = $this->send($thiefApi, 'POST', '/auth/v1/factors/'.$factorId.'/challenge')->assertCreated()->json('id');
        foreach (['111111', '222222', '333333'] as $guess) {
            $this->send($thiefApi, 'POST', '/auth/v1/factors/'.$factorId.'/verify', ['challenge_id' => $challenge, 'code' => $guess])
                ->assertStatus(401);
        }
        $this->send($thiefApi, 'POST', '/auth/v1/factors/'.$factorId.'/verify', ['challenge_id' => $challenge, 'code' => $this->codeFor($secret)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'challenge_expired');

        // A verified factor refuses a verification without a challenge.
        $this->send($thiefApi, 'POST', '/auth/v1/factors/'.$factorId.'/verify', ['code' => $this->codeFor($secret)])
            ->assertStatus(422)
            ->assertJsonPath('code', 'challenge_required');

        $this->assertSame(0, AuthSession::query()->where('user_id', $user->id)->active()->where('aal', 'aal2')->count());
        $this->assertGreaterThanOrEqual(3, AuditLog::query()->where('user_id', $user->id)->where('event', 'mfa_failed')->count());

        // The owner, with the authenticator: challenge + code -> aal2 tokens.
        $owner = $this->tokenLogin($user, 'owner');
        $ownerApi = $this->tokenDevice($owner['token']);
        $challenge = $this->send($ownerApi, 'POST', '/auth/v1/factors/'.$factorId.'/challenge')->assertCreated()->json('id');
        $elevated = $this->send($ownerApi, 'POST', '/auth/v1/factors/'.$factorId.'/verify', ['challenge_id' => $challenge, 'code' => $this->codeFor($secret)])
            ->assertOk()
            ->assertJsonPath('aal', 'aal2')
            ->json();

        $this->assertArrayHasKey('access_token', $elevated, 'a token session gets fresh aal2 tokens');
        $this->assertNotSame($owner['token'], $elevated['access_token']);
        $ownerAal2 = $this->tokenDevice($elevated['access_token']);
        $this->send($ownerAal2, 'GET', '/api/user-menus')->assertOk();

        // The thief's sessions did not move.
        $this->send($thiefApi, 'GET', '/api/user-menus')->assertStatus(403);
        $this->send($thiefBrowser, 'GET', '/api/user-menus')->assertStatus(403);
    }

    public function test_the_email_code_stays_available_as_a_factor(): void
    {
        $user = $this->makeUser('user', true);
        $device = $this->browserLogin($user);

        // Legacy account setting reported as a factor; the pending e-mail
        // code of the application flow elevates the session.
        $this->send($device, 'GET', '/auth/v1/factors')
            ->assertOk()
            ->assertJsonPath('factors.0.type', 'email')
            ->assertJsonPath('factors.0.status', 'verified')
            ->assertJsonPath('aal', 'aal1');
        $this->verifyEmailOtp($device, $user)->assertOk();
        $this->send($device, 'GET', '/auth/v1/factors')->assertOk()->assertJsonPath('aal', 'aal2');

        // Explicit e-mail factor through the API: challenge sends a code.
        $plain = $this->makeUser();
        $api = $this->tokenDevice($this->tokenLogin($plain)['token']);
        $factor = $this->send($api, 'POST', '/auth/v1/factors', ['factor_type' => 'email'])->assertCreated()->assertJsonPath('status', 'verified')->json();

        $this->travel(2)->minutes();
        $challenge = $this->send($api, 'POST', '/auth/v1/factors/'.$factor['id'].'/challenge')->assertCreated()->json('id');
        $otpId = MfaChallenge::query()->find($challenge)->otp_id;
        $this->assertNotNull($otpId);
        $this->forceOtpCode($otpId, '12345');

        $this->send($api, 'POST', '/auth/v1/factors/'.$factor['id'].'/verify', ['challenge_id' => $challenge, 'code' => '99999'])->assertStatus(401);
        $this->send($api, 'POST', '/auth/v1/factors/'.$factor['id'].'/verify', ['challenge_id' => $challenge, 'code' => '12345'])
            ->assertOk()
            ->assertJsonPath('aal', 'aal2');
    }

    public function test_recovery_codes_are_hashed_and_single_use(): void
    {
        $user = $this->makeUser();
        $secret = $this->enrollTotp($user);
        $device = $this->browserLogin($user);
        $factorId = MfaFactor::query()->where('user_id', $user->id)->sole()->id;

        $this->elevate($device, $factorId, $secret);

        $codes = $this->send($device, 'POST', '/auth/v1/recovery-codes')->assertCreated()->json('codes');
        $this->assertCount(8, $codes);
        foreach ($codes as $code) {
            $this->assertDatabaseMissing('auth_recovery_codes', ['code_hash' => $code]);
        }
        $this->assertSame(8, $this->send($device, 'GET', '/auth/v1/factors')->json('recovery_codes_remaining'));

        // Lost the phone: a new login uses a recovery code instead.
        $phone = $this->browserLogin($user);
        $this->send($phone, 'GET', '/api/user-menus')->assertStatus(403);
        $this->send($phone, 'POST', '/auth/v1/recovery-codes/verify', ['code' => 'nope-nope'])->assertStatus(401);
        $this->send($phone, 'POST', '/auth/v1/recovery-codes/verify', ['code' => $codes[0]])
            ->assertOk()
            ->assertJsonPath('aal', 'aal2')
            ->assertJsonPath('recovery_codes_remaining', 7);
        $this->send($phone, 'GET', '/api/user-menus')->assertOk();

        // Single use.
        $tablet = $this->browserLogin($user);
        $this->send($tablet, 'POST', '/auth/v1/recovery-codes/verify', ['code' => $codes[0]])->assertStatus(401);
        $this->send($tablet, 'POST', '/auth/v1/recovery-codes/verify', ['code' => strtoupper($codes[1])])->assertOk();

        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'recovery_code_used']);
    }

    public function test_unenrolling_needs_aal2_and_an_admin_can_reset_the_factors(): void
    {
        $user = $this->makeUser();
        $secret = $this->enrollTotp($user);
        $device = $this->browserLogin($user);
        $factorId = MfaFactor::query()->where('user_id', $user->id)->sole()->id;

        $this->send($device, 'DELETE', '/auth/v1/factors/'.$factorId)->assertStatus(403);
        $this->elevate($device, $factorId, $secret);
        $this->send($device, 'DELETE', '/auth/v1/factors/'.$factorId)->assertOk();
        $this->assertDatabaseMissing('auth_mfa_factors', ['id' => $factorId]);

        // The account is no longer gated.
        $again = $this->browserLogin($user);
        $this->send($again, 'GET', '/api/user-menus')->assertOk();

        // Enrolled again, device lost: an administrator resets the factors.
        $secret = $this->enrollTotp($user);
        $locked = $this->browserLogin($user);
        $this->send($locked, 'GET', '/api/user-menus')->assertStatus(403);

        $admin = $this->makeUser('admin');
        $adminDevice = $this->browserLogin($admin);
        $this->send($adminDevice, 'DELETE', '/auth/v1/admin/users/'.$user->id.'/factors')->assertOk()->assertJsonPath('factors_removed', 1);

        $this->send($locked, 'GET', '/api/user-menus')->assertOk();
        $this->assertSame(0, MfaFactor::query()->where('user_id', $user->id)->count());
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'mfa_reset']);

        // Not for ordinary users, and not for an admin whose login is old.
        $this->send($device, 'DELETE', '/auth/v1/admin/users/'.$user->id.'/factors')->assertStatus(403);
        $this->travel(10)->minutes();
        $this->send($adminDevice, 'DELETE', '/auth/v1/admin/users/'.$user->id.'/factors')
            ->assertStatus(403)
            ->assertJsonPath('reauthentication_required', true);
    }

    public function test_factors_of_another_user_are_invisible(): void
    {
        $alice = $this->makeUser();
        $this->enrollTotp($alice);
        $aliceFactor = MfaFactor::query()->where('user_id', $alice->id)->sole()->id;

        $bob = $this->browserLogin($this->makeUser());
        $this->send($bob, 'POST', '/auth/v1/factors/'.$aliceFactor.'/challenge')->assertStatus(404);
        $this->send($bob, 'POST', '/auth/v1/factors/'.$aliceFactor.'/verify', ['code' => '123456'])->assertStatus(404);
        $this->send($bob, 'GET', '/auth/v1/factors')->assertOk()->assertJsonCount(0, 'factors');
    }

    /**
     * A password alone must not add an authenticator either: enrolling a
     * factor and verifying its first code elevates the session, so an
     * account already gated only enrols from aal2 (Supabase: AAL2 required
     * to enroll a new factor when a verified one exists).
     */
    public function test_a_gated_account_cannot_enrol_a_new_factor_from_an_aal1_session(): void
    {
        $user = $this->makeUser();
        $secret = $this->enrollTotp($user);
        $factorId = MfaFactor::query()->where('user_id', $user->id)->sole()->id;

        $thiefBrowser = $this->browserLogin($user);
        $thiefApi = $this->tokenDevice($this->tokenLogin($user, 'thief')['token']);

        foreach ([$thiefBrowser, $thiefApi] as $device) {
            $this->send($device, 'POST', '/auth/v1/factors', ['factor_type' => 'totp'])
                ->assertStatus(403)
                ->assertJsonPath('aal_required', 'aal2');
            $this->send($device, 'POST', '/auth/v1/factors', ['factor_type' => 'email'])->assertStatus(403);
        }
        $this->assertSame(1, MfaFactor::query()->where('user_id', $user->id)->count());
        $this->send($thiefBrowser, 'GET', '/api/user-menus')->assertStatus(403);

        // The legacy e-mail OTP setting gates the enrollment the same way.
        $emailAccount = $this->browserLogin($this->makeUser('user', true));
        $this->send($emailAccount, 'POST', '/auth/v1/factors', ['factor_type' => 'totp'])->assertStatus(403);

        // The owner, once at aal2, adds a second authenticator.
        $this->elevate($thiefBrowser, $factorId, $secret);
        $this->send($thiefBrowser, 'POST', '/auth/v1/factors', ['factor_type' => 'totp', 'friendly_name' => 'Tablet'])
            ->assertCreated()
            ->assertJsonPath('friendly_name', 'Tablet');
    }

    /**
     * The e-mailed code of the application (/api/send-otp, /api/verify-otp)
     * is a second factor of the accounts that enabled it only: a password
     * plus the mailbox must not open an account gated by an authenticator
     * app (that fallback would downgrade the factor its owner chose).
     */
    public function test_the_email_code_does_not_replace_the_authenticator_of_a_totp_only_account(): void
    {
        $user = $this->makeUser();
        $secret = $this->enrollTotp($user);
        $factorId = MfaFactor::query()->where('user_id', $user->id)->sole()->id;

        $thief = $this->browserLogin($user);
        $this->assertTrue($thief['otp_required']);
        $this->assertNull($thief['otp_id']);

        $this->send($thief, 'POST', '/api/send-otp')
            ->assertStatus(403)
            ->assertJsonPath('email_otp_enabled', false)
            ->assertJsonMissingPath('otp_required');
        $this->assertSame(0, $user->otps()->count(), 'no code was e-mailed');

        // A code forged in the table (or left by an older flow) is refused too.
        $otp = $user->otps()->create(['code' => '12345', 'status' => OtpStatus::ACTIVE, 'ip_address' => '127.0.0.1']);
        $this->send($thief, 'POST', '/api/verify-otp', ['otp_id' => $otp->id, 'code' => '12345'])->assertStatus(403);

        $this->send($thief, 'GET', '/api/user-menus')->assertStatus(403)->assertJsonPath('otp_required', true);
        $this->send($thief, 'GET', '/api/authenticate')->assertOk()->assertJsonPath('otp_pending', true)->assertJsonPath('aal', 'aal1');
        $this->assertSame(0, AuthSession::query()->where('user_id', $user->id)->active()->where('aal', 'aal2')->count());

        // The authenticator still does.
        $this->elevate($thief, $factorId, $secret);
        $this->send($thief, 'GET', '/api/user-menus')->assertOk();

        // An account that chose the e-mail code keeps it (with or without an app).
        $emailAccount = $this->makeUser('user', true);
        $emailDevice = $this->browserLogin($emailAccount);
        $this->verifyEmailOtp($emailDevice, $emailAccount)->assertOk();
        $this->send($emailDevice, 'GET', '/api/user-menus')->assertOk();

        $both = $this->makeUser();
        $this->enrollTotp($both);
        $both->toggleOtp(true);
        $bothDevice = $this->browserLogin($both);
        $this->send($bothDevice, 'GET', '/api/user-menus')->assertStatus(403);
        $this->verifyEmailOtp($bothDevice, $both)->assertOk();
        $this->send($bothDevice, 'GET', '/api/user-menus')->assertOk();
    }

    /**
     * Session fixation: the Laravel session id a browser carried while it
     * only knew the password is not the id of the aal2 session (the e-mail
     * OTP path of the application already regenerates it).
     */
    public function test_reaching_aal2_regenerates_the_browser_session_id(): void
    {
        $user = $this->makeUser();
        $secret = $this->enrollTotp($user);
        $factorId = MfaFactor::query()->where('user_id', $user->id)->sole()->id;
        $cookie = config('session.cookie');

        $device = $this->browserLogin($user);
        $before = $device['jar'][$cookie];
        $this->assertNotEmpty($before);

        $this->elevate($device, $factorId, $secret);

        $after = $device['jar'][$cookie];
        $this->assertNotSame($before, $after, 'the session id changes with the assurance level');
        $this->send($device, 'GET', '/api/user-menus')->assertOk();
        $this->assertSame(
            hash('sha256', $after),
            AuthSession::query()->where('user_id', $user->id)->active()->where('aal', 'aal2')->sole()->session_hash,
        );

        // The old id is dead: a client that fixed it before the login is anonymous.
        $stale = ['jar' => [$cookie => $before]];
        $this->send($stale, 'GET', '/api/authenticate')->assertOk()->assertJsonPath('status', false);
        $this->send($stale, 'GET', '/api/user-menus')->assertStatus(401);

        // Same for a recovery code.
        $code = $this->send($device, 'POST', '/auth/v1/recovery-codes')->assertCreated()->json('codes.0');
        $phone = $this->browserLogin($user);
        $beforeRecovery = $phone['jar'][$cookie];
        $this->send($phone, 'POST', '/auth/v1/recovery-codes/verify', ['code' => $code])->assertOk()->assertJsonPath('aal', 'aal2');
        $this->assertNotSame($beforeRecovery, $phone['jar'][$cookie]);
        $this->send($phone, 'GET', '/api/user-menus')->assertOk();
    }

    /**
     * The login of an account with an authenticator app says the second
     * factor is awaited (as it does for the e-mail code), so the front goes
     * to the second-factor page instead of discovering the 403 on /index.
     */
    public function test_the_login_reports_the_pending_second_factor_of_a_totp_account(): void
    {
        $user = $this->makeUser();
        $this->enrollTotp($user);

        $device = $this->browserLogin($user);
        $this->assertTrue($device['otp_required']);
        $this->assertNull($device['otp_id']);

        $plain = $this->browserLogin($this->makeUser());
        $this->assertFalse($plain['otp_required']);
    }

    /**
     * GET /api/authenticate is the single call the Angular AuthClient makes:
     * it must say where the session stands (aal) and where it must go
     * (mfa_required), for a TOTP account as for one without any factor.
     */
    public function test_authenticate_reports_the_assurance_level_read_by_the_web_client(): void
    {
        $this->getJson('/api/authenticate')
            ->assertOk()
            ->assertJsonPath('status', false)
            ->assertJsonPath('aal', null)
            ->assertJsonPath('mfa_required', false);

        $user = $this->makeUser();
        $secret = $this->enrollTotp($user);
        $factorId = MfaFactor::query()->where('user_id', $user->id)->sole()->id;
        $browser = $this->browserLogin($user);

        $this->send($browser, 'GET', '/api/authenticate')
            ->assertOk()
            ->assertJsonPath('otp_pending', true)
            ->assertJsonPath('aal', 'aal1')
            ->assertJsonPath('mfa_required', true)
            ->assertJsonMissingPath('user.email');

        $this->elevate($browser, $factorId, $secret);

        $this->send($browser, 'GET', '/api/authenticate')
            ->assertOk()
            ->assertJsonPath('otp_pending', false)
            ->assertJsonPath('aal', 'aal2')
            ->assertJsonPath('mfa_required', true)
            ->assertJsonPath('user.email', $user->email);

        $plain = $this->makeUser();
        $plainBrowser = $this->browserLogin($plain);
        $this->send($plainBrowser, 'GET', '/api/authenticate')
            ->assertOk()
            ->assertJsonPath('otp_pending', false)
            ->assertJsonPath('aal', 'aal1')
            ->assertJsonPath('mfa_required', false);
    }

    /**
     * The AuthClient calls /auth/v1 cross-origin (localhost:4200 -> :8000)
     * with its cookie: the package adds the prefix to the CORS paths.
     */
    public function test_the_auth_api_answers_the_spa_preflight(): void
    {
        $this->call('OPTIONS', '/auth/v1/factors', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:4200',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ])
            ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:4200')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /** Enrolls and verifies a TOTP factor from a throw-away token session. */
    private function enrollTotp(User $user): string
    {
        $api = $this->tokenDevice($this->tokenLogin($user, 'setup')['token']);
        $enrolled = $this->send($api, 'POST', '/auth/v1/factors', ['factor_type' => 'totp'])->assertCreated()->json();
        $this->send($api, 'POST', '/auth/v1/factors/'.$enrolled['id'].'/verify', ['code' => $this->codeFor($enrolled['totp']['secret'])])->assertOk();
        $this->send($api, 'POST', '/auth/v1/logout')->assertOk();

        return $enrolled['totp']['secret'];
    }

    private function elevate(array &$device, string $factorId, string $secret): void
    {
        $challenge = $this->send($device, 'POST', '/auth/v1/factors/'.$factorId.'/challenge')->assertCreated()->json('id');
        $this->send($device, 'POST', '/auth/v1/factors/'.$factorId.'/verify', ['challenge_id' => $challenge, 'code' => $this->codeFor($secret)])
            ->assertOk()
            ->assertJsonPath('aal', 'aal2');
    }

    /**
     * The code of a new time step each time: a TOTP code is accepted once,
     * so the tests let the clock move like a user waiting for the next code.
     */
    private function codeFor(string $secret): string
    {
        $this->travel(90)->seconds();

        return Totp::fromConfig()->code($secret);
    }

    public function test_a_totp_code_cannot_be_used_twice(): void
    {
        $user = $this->makeUser();
        $secret = $this->enrollTotp($user);
        $factorId = MfaFactor::query()->where('user_id', $user->id)->sole()->id;
        $code = $this->codeFor($secret);

        $first = $this->tokenDevice($this->tokenLogin($user, 'first')['token']);
        $challenge = $this->send($first, 'POST', '/auth/v1/factors/'.$factorId.'/challenge')->assertCreated()->json('id');
        $this->send($first, 'POST', '/auth/v1/factors/'.$factorId.'/verify', ['challenge_id' => $challenge, 'code' => $code])->assertOk();

        // The same code, seen or captured, on another device inside its window.
        $second = $this->tokenDevice($this->tokenLogin($user, 'second')['token']);
        $challenge = $this->send($second, 'POST', '/auth/v1/factors/'.$factorId.'/challenge')->assertCreated()->json('id');
        $this->assertNotSame(200, $this->send($second, 'POST', '/auth/v1/factors/'.$factorId.'/verify', ['challenge_id' => $challenge, 'code' => $code])->status());
    }
}
