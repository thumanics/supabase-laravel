<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Notifications\sendEmailNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\OneTimeToken;
use SupabaseLaravel\Auth\Notifications\EmailChangeNotification;
use SupabaseLaravel\Auth\Notifications\MagicLinkNotification;
use SupabaseLaravel\Auth\Services\Jwt;
use SupabaseLaravel\Auth\Settings\AuthSettings;

/**
 * The wire contract of GoTrue on /auth/v1, as the official supabase-js
 * `auth` client uses it: the bodies it sends (taken from auth-js
 * GoTrueClient.ts) and the keys of the answers it reads (lib/fetch.ts).
 */
class GoTrueCompatTest extends AuthTestCase
{
    private const NEW_PASSWORD = 'Zk9!vQ2#Lm7@xR4w';

    /** Keys of the GoTrue user object every answer carries. */
    private const USER_KEYS = [
        'id', 'aud', 'role', 'email', 'email_confirmed_at', 'phone', 'confirmed_at', 'last_sign_in_at',
        'app_metadata', 'user_metadata', 'identities', 'created_at', 'updated_at', 'is_anonymous',
    ];

    /** Keys supabase-js needs to call an answer a session (`hasSession`). */
    private const SESSION_KEYS = ['access_token', 'token_type', 'expires_in', 'expires_at', 'refresh_token', 'user'];

    /**
     * A request as supabase-js sends it before anybody signs in: the anon
     * key as the Bearer token and as `apikey`, the API version it speaks.
     *
     * @param  array<string, mixed>  $body
     */
    private function anon(string $method, string $uri, array $body = []): TestResponse
    {
        $device = ['token' => 'anon.key.of-the-project'];

        return $this->send($device, $method, $uri, $body, $this->clientHeaders());
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function as(string $token, string $method, string $uri, array $body = []): TestResponse
    {
        $device = ['token' => $token];

        return $this->send($device, $method, $uri, $body, $this->clientHeaders());
    }

    /**
     * @return array<string, string>
     */
    private function clientHeaders(): array
    {
        return [
            'apikey' => 'anon.key.of-the-project',
            'X-Supabase-Api-Version' => '2024-01-01',
            'X-Client-Info' => 'supabase-js-web/2.57.0',
            'Accept-Language' => 'en',
        ];
    }

    /**
     * The query of the link the last e-mail of that type carried.
     *
     * @return array<string, string>
     */
    private function mailedQuery(User $user, string $type): array
    {
        $urls = Notification::sent($user, sendEmailNotification::class, fn (sendEmailNotification $mail): bool => $mail->type === $type)
            ->map(fn (sendEmailNotification $mail): string => (string) $mail->verificationUrl);

        $this->assertNotEmpty($urls->all(), "no {$type} e-mail was sent");
        parse_str((string) parse_url((string) $urls->last(), PHP_URL_QUERY), $query);

        return $query;
    }

    private function mailCount(User $user, string $type): int
    {
        return Notification::sent($user, sendEmailNotification::class, fn (sendEmailNotification $mail): bool => $mail->type === $type)->count();
    }

    // ------------------------------------------------------------------
    // The whole journey of a supabase-js client
    // ------------------------------------------------------------------

    public function test_the_requests_of_supabase_js_get_the_answers_it_reads(): void
    {
        // signUp({ email, password, options: { data } })
        $signup = $this->anon('POST', '/auth/v1/signup', [
            'email' => 'Ada@Example.test',
            'password' => self::NEW_PASSWORD,
            'data' => ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'plan' => 'free'],
            'gotrue_meta_security' => [],
            'code_challenge' => null,
            'code_challenge_method' => null,
        ])->assertOk();

        // No session yet: supabase-js takes the whole answer as the user.
        $signup->assertJsonMissingPath('access_token')
            ->assertJsonStructure(['id', 'aud', 'role', 'email', 'confirmation_sent_at', 'app_metadata', 'user_metadata', 'identities', 'created_at'])
            ->assertJsonPath('email', 'ada@example.test')
            ->assertJsonPath('user_metadata.plan', 'free');

        $user = User::query()->where('email', 'ada@example.test')->sole();
        $this->assertTrue($user->hasRole('user'));
        $this->assertNull($user->email_verified_at);
        $this->assertSame('Ada', $user->first_name);
        $this->assertEquals(['first_name' => 'Ada', 'last_name' => 'Lovelace', 'plan' => 'free'], $user->raw_user_meta_data);
        $this->assertSame(1, $this->mailCount($user, 'verify_email'));
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'signup']);

        // signInWithPassword before the address is confirmed.
        $credentials = ['email' => 'ada@example.test', 'password' => self::NEW_PASSWORD, 'gotrue_meta_security' => []];
        $this->anon('POST', '/auth/v1/token?grant_type=password', $credentials)
            ->assertStatus(403)
            ->assertJsonPath('error_code', 'email_not_confirmed')
            ->assertJsonPath('code', 'email_not_verified')
            ->assertJsonStructure(['msg', 'message', 'error', 'error_description']);

        // resend({ type: 'signup', email })
        $this->anon('POST', '/auth/v1/resend', ['email' => 'ada@example.test', 'type' => 'signup', 'gotrue_meta_security' => []])
            ->assertOk()->assertExactJson([]);
        $this->assertSame(2, $this->mailCount($user, 'verify_email'));

        $user->markEmailAsVerified();

        // signInWithPassword
        $session = $this->anon('POST', '/auth/v1/token?grant_type=password', $credentials)
            ->assertOk()
            ->assertJsonStructure(self::SESSION_KEYS)
            ->assertJsonStructure(['user' => self::USER_KEYS])
            ->assertJsonPath('token_type', 'bearer')
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.aud', 'authenticated')
            ->assertJsonPath('user.role', 'authenticated')
            ->assertJsonPath('user.app_metadata.provider', 'email')
            ->assertJsonPath('user.app_metadata.providers', ['email'])
            ->assertJsonPath('user.app_metadata.roles', ['user'])
            ->assertJsonPath('user.user_metadata.plan', 'free')
            ->assertJsonPath('user.identities.0.provider', 'email')
            ->assertJsonPath('user.is_anonymous', false)
            ->json();
        $this->assertNotNull($session['user']['email_confirmed_at']);
        $this->assertNotNull($session['user']['last_sign_in_at']);
        $this->assertIsInt($session['expires_in']);
        $this->assertIsInt($session['expires_at']);

        // getUser(): the user at the top level.
        $this->as($session['access_token'], 'GET', '/auth/v1/user')
            ->assertOk()
            ->assertJsonStructure(self::USER_KEYS)
            ->assertJsonStructure(['factors', 'session_id', 'aal', 'mfa_required'])
            ->assertJsonPath('id', $user->id)
            ->assertJsonPath('email', 'ada@example.test')
            ->assertJsonMissingPath('user');

        // updateUser({ data })
        $this->as($session['access_token'], 'PUT', '/auth/v1/user', ['data' => ['plan' => 'pro'], 'code_challenge' => null, 'code_challenge_method' => null])
            ->assertOk()
            ->assertJsonStructure(self::USER_KEYS)
            ->assertJsonPath('user_metadata.plan', 'pro')
            ->assertJsonPath('user_metadata.first_name', 'Ada');

        // The refresh of the session answers the user as well.
        $refreshed = $this->anon('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $session['refresh_token']])
            ->assertOk()
            ->assertJsonStructure(self::SESSION_KEYS)
            ->assertJsonStructure(['user' => self::USER_KEYS])
            ->assertJsonPath('user.id', $user->id)
            ->assertJsonPath('user.user_metadata.plan', 'pro')
            ->json();

        // signOut(): POST /logout?scope=global with the access token.
        $this->as($refreshed['access_token'], 'POST', '/auth/v1/logout?scope=global')->assertSuccessful();
        $this->as($refreshed['access_token'], 'GET', '/auth/v1/user')
            ->assertStatus(401)
            ->assertJsonPath('error_code', 'bad_jwt');
    }

    // ------------------------------------------------------------------
    // POST /signup
    // ------------------------------------------------------------------

    public function test_a_sign_up_never_tells_whether_the_address_has_an_account(): void
    {
        $existing = $this->makeUser();
        $body = ['email' => strtoupper($existing->email), 'password' => self::NEW_PASSWORD, 'data' => ['plan' => 'free']];

        $taken = $this->anon('POST', '/auth/v1/signup', $body)->assertOk()->json();
        $fresh = $this->anon('POST', '/auth/v1/signup', ['email' => 'new@example.test'] + $body)->assertOk()->json();

        $this->assertSame(array_keys($fresh), array_keys($taken));
        $this->assertSame([], $taken['identities']);
        $this->assertSame([], $fresh['identities']);
        $this->assertNotSame($existing->id, $taken['id']);
        $this->assertNotSame(User::query()->where('email', 'new@example.test')->sole()->id, $fresh['id']);
        $this->assertSame(['provider' => 'email', 'providers' => ['email']], $taken['app_metadata']);

        // Nothing changed for the account that was there, and no e-mail left.
        $this->assertSame(1, User::query()->whereRaw('lower(email) = ?', [strtolower($existing->email)])->count());
        $this->assertTrue(Hash::check(self::PASSWORD, $existing->fresh()->password));
        $this->assertNull($existing->fresh()->raw_user_meta_data);
        Notification::assertNothingSentTo($existing);
    }

    public function test_a_sign_up_follows_the_switch_the_password_rules_and_the_limit_of_the_project(): void
    {
        $body = ['email' => 'ada@example.test', 'password' => self::NEW_PASSWORD];

        // A weak password, with the GoTrue code supabase-js turns into AuthWeakPasswordError.
        $this->anon('POST', '/auth/v1/signup', ['password' => 'short'] + $body)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'weak_password')
            ->assertJsonPath('weak_password.reasons', ['length'])
            ->assertJsonStructure(['msg', 'errors' => ['password']]);

        $this->anon('POST', '/auth/v1/signup', ['password' => self::NEW_PASSWORD])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'validation_failed');

        // Metadata larger than what a token may carry.
        $this->anon('POST', '/auth/v1/signup', $body + ['data' => ['blob' => str_repeat('x', 5000)]])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'validation_failed');

        // The limit of accounts of the project.
        config(['projects.current_limits.max_users' => User::query()->count()]);
        $this->anon('POST', '/auth/v1/signup', $body)->assertStatus(403)->assertJsonPath('code', 'project_limit_reached');
        config(['projects.current_limits.max_users' => null]);

        // "Allow new users to sign up" turned off.
        app(AuthSettings::class)->update([AuthSettings::SIGNUP_ENABLED => false]);
        $this->anon('POST', '/auth/v1/signup', $body)
            ->assertStatus(403)
            ->assertJsonPath('code', 'signup_disabled')
            ->assertJsonPath('error_code', 'signup_disabled');

        $this->assertSame(0, User::query()->where('email', 'ada@example.test')->count());
    }

    public function test_the_public_endpoints_ask_for_the_captcha_where_supabase_js_puts_it(): void
    {
        config(['supabase-auth.captcha.enabled' => true, 'supabase-auth.captcha.provider' => 'pow']);

        $routes = [
            ['/auth/v1/signup', ['email' => 'ada@example.test', 'password' => self::NEW_PASSWORD]],
            ['/auth/v1/recover', ['email' => 'ada@example.test']],
            ['/auth/v1/resend', ['email' => 'grace@example.test', 'type' => 'signup']],
            ['/auth/v1/otp', ['email' => 'ada@example.test']],
        ];

        foreach ($routes as [$uri, $body]) {
            $this->anon('POST', $uri, $body + ['gotrue_meta_security' => []])
                ->assertStatus(422)
                ->assertJsonPath('code', 'captcha_required')
                ->assertJsonPath('error_code', 'captcha_failed');

            // Read from `gotrue_meta_security.captcha_token`: a wrong one is refused as wrong.
            $this->anon('POST', $uri, $body + ['gotrue_meta_security' => ['captcha_token' => 'not-a-solution']])
                ->assertStatus(422)
                ->assertJsonPath('code', 'captcha_invalid')
                ->assertJsonPath('error_code', 'captcha_failed');
        }

        $this->assertSame(0, User::query()->count());
    }

    public function test_the_new_public_endpoints_are_rate_limited(): void
    {
        $limits = [
            ['/auth/v1/signup', ['email' => 'ada@example.test', 'password' => 'short'], 5],
            ['/auth/v1/recover', ['email' => 'nobody@example.test'], 3],
            ['/auth/v1/otp', ['email' => 'nobody2@example.test'], 3],
        ];

        foreach ($limits as [$uri, $body, $allowed]) {
            for ($attempt = 0; $attempt < $allowed; $attempt++) {
                $this->assertNotSame(429, $this->anon('POST', $uri, $body)->getStatusCode(), $uri);
            }

            $this->anon('POST', $uri, $body)
                ->assertStatus(429)
                ->assertJsonPath('error_code', 'over_request_rate_limit')
                ->assertJsonStructure(['msg', 'message']);
        }

        // /resend shares the limiter of /recover, per address and e-mail.
        $this->anon('POST', '/auth/v1/resend', ['email' => 'nobody@example.test', 'type' => 'signup'])->assertStatus(429);
    }

    // ------------------------------------------------------------------
    // POST /recover, /resend, /verify (recovery)
    // ------------------------------------------------------------------

    public function test_a_recovery_opens_a_session_that_sets_the_new_password(): void
    {
        $user = $this->makeUser();
        $stale = $this->tokenLogin($user);

        // resetPasswordForEmail(email)
        $this->anon('POST', '/auth/v1/recover', ['email' => $user->email, 'code_challenge' => null, 'code_challenge_method' => null, 'gotrue_meta_security' => []])
            ->assertOk()->assertExactJson([]);
        $query = $this->mailedQuery($user, 'reset_password');
        $this->assertSame($user->email, $query['email']);
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'recovery_requested']);

        // verifyOtp({ email, token, type: 'recovery' })
        $this->anon('POST', '/auth/v1/verify', ['type' => 'recovery', 'email' => $user->email, 'token' => 'forged', 'gotrue_meta_security' => []])
            ->assertStatus(401)
            ->assertJsonPath('code', 'invalid_token')
            ->assertJsonPath('error_code', 'otp_expired');
        $this->anon('POST', '/auth/v1/verify', ['type' => 'recovery', 'token_hash' => $query['token']])->assertStatus(401);

        $session = $this->anon('POST', '/auth/v1/verify', ['type' => 'recovery', 'email' => $user->email, 'token' => $query['token'], 'gotrue_meta_security' => []])
            ->assertOk()
            ->assertJsonStructure(self::SESSION_KEYS)
            ->assertJsonPath('user.id', $user->id)
            ->json();
        $this->assertSame('recovery', app(Jwt::class)->decode($session['access_token'])['amr'][0]['method']);

        // Single use.
        $this->anon('POST', '/auth/v1/verify', ['type' => 'recovery', 'email' => $user->email, 'token' => $query['token']])->assertStatus(401);

        // updateUser({ password })
        $this->as($session['access_token'], 'PUT', '/auth/v1/user', ['password' => self::PASSWORD])
            ->assertStatus(422)->assertJsonPath('error_code', 'same_password');
        $this->as($session['access_token'], 'PUT', '/auth/v1/user', ['password' => self::NEW_PASSWORD])
            ->assertOk()->assertJsonPath('id', $user->id);

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'password_changed']);

        // The other sessions are cut, the one that changed the password stays.
        $this->as($stale['token'], 'GET', '/auth/v1/user')->assertStatus(401);
        $this->as($session['access_token'], 'GET', '/auth/v1/user')->assertOk();

        $this->anon('POST', '/auth/v1/token?grant_type=password', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertStatus(400)
            ->assertJsonPath('code', 'invalid_grant')
            ->assertJsonPath('error', 'invalid_grant')
            ->assertJsonPath('error_code', 'invalid_credentials');
        $this->anon('POST', '/auth/v1/token?grant_type=password', ['email' => $user->email, 'password' => self::NEW_PASSWORD])->assertOk();
    }

    public function test_recover_and_resend_answer_the_same_whatever_the_address(): void
    {
        $verified = $this->makeUser();
        $unverified = User::factory()->create(['email_verified_at' => null]);
        $blocked = $this->makeUser();
        $blocked->forceFill(['is_blocked' => true])->save();

        foreach (['nobody@example.test', $unverified->email, $blocked->email] as $email) {
            $this->anon('POST', '/auth/v1/recover', ['email' => $email])->assertOk()->assertExactJson([]);
        }
        $this->assertSame(0, $this->mailCount($unverified, 'reset_password'));
        $this->assertSame(0, $this->mailCount($blocked, 'reset_password'));
        $this->assertDatabaseCount('password_reset_tokens', 0);

        foreach (['nobody@example.test', $verified->email, $blocked->email, $unverified->email] as $email) {
            $this->anon('POST', '/auth/v1/resend', ['email' => $email, 'type' => 'signup'])->assertOk()->assertExactJson([]);
        }
        $this->assertSame(0, $this->mailCount($verified, 'verify_email'));
        $this->assertSame(0, $this->mailCount($blocked, 'verify_email'));
        $this->assertSame(1, $this->mailCount($unverified, 'verify_email'));

        $this->anon('POST', '/auth/v1/resend', ['email' => $verified->email, 'type' => 'sms'])
            ->assertStatus(422)->assertJsonPath('error_code', 'validation_failed');
    }

    // ------------------------------------------------------------------
    // POST /otp {email}, POST /verify (email, magiclink, signup, token_hash)
    // ------------------------------------------------------------------

    public function test_an_email_otp_request_mails_a_link_every_email_type_verifies(): void
    {
        $user = $this->makeUser();

        // signInWithOtp({ email })
        $body = ['data' => [], 'create_user' => true, 'gotrue_meta_security' => [], 'code_challenge' => null, 'code_challenge_method' => null];
        $this->anon('POST', '/auth/v1/otp', ['email' => 'nobody@example.test'] + $body)->assertOk()->assertExactJson([]);
        $this->assertSame(0, User::query()->where('email', 'nobody@example.test')->count(), 'create_user never creates an account');

        $this->anon('POST', '/auth/v1/otp', ['email' => $user->email] + $body)->assertOk()->assertExactJson([]);
        $token = $this->magicToken($user);

        // verifyOtp({ token_hash, type: 'email' }): no address, and `options` spread in the body.
        $this->anon('POST', '/auth/v1/verify', ['type' => 'email', 'token_hash' => 'forged', 'options' => [], 'gotrue_meta_security' => []])
            ->assertStatus(401)->assertJsonPath('error_code', 'otp_expired');
        $session = $this->anon('POST', '/auth/v1/verify', ['type' => 'email', 'token_hash' => $token, 'options' => [], 'gotrue_meta_security' => []])
            ->assertOk()
            ->assertJsonStructure(self::SESSION_KEYS)
            ->assertJsonStructure(['user' => self::USER_KEYS])
            ->assertJsonPath('user.id', $user->id)
            ->json();
        $this->assertSame('otp', app(Jwt::class)->decode($session['access_token'])['amr'][0]['method']);
        $this->anon('POST', '/auth/v1/verify', ['type' => 'email', 'token_hash' => $token])->assertStatus(401);

        // verifyOtp({ email, token, type: 'signup' }) confirms an address that never was.
        $pending = User::factory()->create(['email_verified_at' => null]);
        $pending->assignRole('user');
        $this->anon('POST', '/auth/v1/otp', ['email' => $pending->email])->assertOk();
        $this->anon('POST', '/auth/v1/verify', ['type' => 'signup', 'email' => $pending->email, 'token' => $this->magicToken($pending)])
            ->assertOk()->assertJsonPath('user.id', $pending->id);
        $this->assertNotNull($pending->fresh()->email_verified_at);

        // A request with neither token nor a known type is a validation error.
        $this->anon('POST', '/auth/v1/verify', ['type' => 'email'])->assertStatus(422)->assertJsonPath('error_code', 'validation_failed');
        $this->anon('POST', '/auth/v1/verify', ['type' => 'sms', 'token' => 'x', 'email' => $user->email])->assertStatus(422);
    }

    private function magicToken(User $user): string
    {
        $url = Notification::sent($user, MagicLinkNotification::class)->last()?->url;
        $this->assertNotNull($url, 'no magic link was sent');
        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

        return (string) $query['token'];
    }

    // ------------------------------------------------------------------
    // PUT /user
    // ------------------------------------------------------------------

    public function test_user_metadata_is_merged_and_never_becomes_an_authorization(): void
    {
        $user = $this->makeUser();
        $token = $this->tokenLogin($user)['token'];

        $this->as($token, 'PUT', '/auth/v1/user', ['data' => ['plan' => 'free', 'roles' => ['admin'], 'theme' => 'dark']])
            ->assertOk()
            ->assertJsonPath('user_metadata.roles', ['admin'])
            ->assertJsonPath('app_metadata.roles', ['user'])
            ->assertJsonPath('roles', ['user']);

        // A key given replaces, a null removes, the others stay.
        $this->as($token, 'PUT', '/auth/v1/user', ['data' => ['plan' => 'pro', 'theme' => null]])
            ->assertOk()
            ->assertJsonPath('user_metadata', ['plan' => 'pro', 'roles' => ['admin']]);
        $this->assertEquals(['plan' => 'pro', 'roles' => ['admin']], $user->fresh()->raw_user_meta_data);
        $this->assertFalse($user->fresh()->hasRole('admin'));

        // Too large once merged: nothing is written.
        $this->as($token, 'PUT', '/auth/v1/user', ['data' => ['a' => str_repeat('x', 2500)]])->assertOk();
        $this->as($token, 'PUT', '/auth/v1/user', ['data' => ['b' => str_repeat('x', 2500)]])
            ->assertStatus(422)->assertJsonPath('error_code', 'validation_failed');
        $this->assertArrayNotHasKey('b', $user->fresh()->raw_user_meta_data);

        // The metadata never leaves through the application's own serialization.
        $this->assertArrayNotHasKey('raw_user_meta_data', $user->fresh()->toArray());
        $this->assertArrayNotHasKey('raw_app_meta_data', $user->fresh()->toArray());

        // The new access token carries it; the roles come from the server.
        $claims = app(Jwt::class)->decode($this->tokenLogin($user)['token']);
        $this->assertSame('pro', $claims['user_metadata']['plan']);
        $this->assertSame(['user'], $claims['app_metadata']['roles']);

        $this->anon('PUT', '/auth/v1/user', ['data' => ['x' => 1]])
            ->assertStatus(401)->assertJsonPath('error_code', 'bad_jwt');
    }

    public function test_a_new_password_or_address_needs_a_recent_authentication(): void
    {
        $user = $this->makeUser();
        $token = $this->tokenLogin($user)['token'];

        $this->travel(6)->minutes();

        foreach ([['password' => self::NEW_PASSWORD], ['email' => 'new@example.test']] as $change) {
            $this->as($token, 'PUT', '/auth/v1/user', $change)
                ->assertStatus(403)
                ->assertJsonPath('reauthentication_required', true)
                ->assertJsonPath('error_code', 'reauthentication_needed');
        }
        // Metadata and the address the account already has need none.
        $this->as($token, 'PUT', '/auth/v1/user', ['data' => ['plan' => 'free'], 'email' => strtoupper($user->email)])->assertOk();

        $this->as($token, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->as($token, 'PUT', '/auth/v1/user', ['password' => 'short'])
            ->assertStatus(422)->assertJsonPath('error_code', 'weak_password');
        $this->as($token, 'PUT', '/auth/v1/user', ['password' => self::NEW_PASSWORD])->assertOk();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));

        // A personal access token never changes the password.
        $personal = $user->createToken('script')->plainTextToken;
        $this->as($personal, 'PUT', '/auth/v1/user', ['password' => self::PASSWORD.'-2'])
            ->assertStatus(403)->assertJsonPath('error_code', 'reauthentication_needed');
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    public function test_an_account_that_must_use_a_second_factor_writes_nothing_before_aal2(): void
    {
        $user = $this->makeUser(otp: true);
        $token = $this->tokenLogin($user)['token'];

        foreach ([['password' => self::NEW_PASSWORD], ['data' => ['plan' => 'pro']], ['phone' => '+33612345678'], ['email' => 'new@example.test']] as $change) {
            $this->as($token, 'PUT', '/auth/v1/user', $change)
                ->assertStatus(403)
                ->assertJsonPath('aal_required', 'aal2')
                ->assertJsonPath('error_code', 'insufficient_aal');
        }

        $user->refresh();
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertNull($user->raw_user_meta_data);
        $this->assertNotSame('+33612345678', $user->phone);
        $this->assertSame(0, OneTimeToken::query()->where('user_id', $user->id)->count());
    }

    public function test_the_address_only_changes_once_the_new_one_is_confirmed(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();
        $oldEmail = $user->email;
        $token = $this->tokenLogin($user)['token'];

        // An address that belongs to somebody else: same answer, no e-mail.
        $taken = $this->as($token, 'PUT', '/auth/v1/user', ['email' => $other->email])->assertOk()
            ->assertJsonPath('email', $oldEmail)
            ->assertJsonPath('new_email', $other->email)
            ->json();
        Notification::assertSentOnDemandTimes(EmailChangeNotification::class, 0);

        $free = $this->as($token, 'PUT', '/auth/v1/user', ['email' => 'New@Example.test', 'code_challenge' => null, 'code_challenge_method' => null])->assertOk()
            ->assertJsonPath('email', $oldEmail)
            ->assertJsonPath('new_email', 'new@example.test')
            ->json();
        $this->assertSame(array_keys($free), array_keys($taken));
        $this->assertNotNull($free['email_change_sent_at']);
        $this->assertSame($oldEmail, $user->fresh()->email);

        $url = null;
        Notification::assertSentOnDemand(EmailChangeNotification::class, function (EmailChangeNotification $mail, array $channels, AnonymousNotifiable $notifiable) use (&$url): bool {
            $url = $mail->url;

            return $notifiable->routes['mail'] === 'new@example.test';
        });
        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);
        $this->assertSame('email_change', $query['type']);
        $this->assertStringStartsWith((string) config('supabase-auth.email_change.redirect'), (string) $url);
        $this->assertSame(1, OneTimeToken::query()->where('user_id', $user->id)->where('type', 'email_change')->count(), 'the first link was replaced');

        // GET /user shows the pending change.
        $this->as($token, 'GET', '/auth/v1/user')->assertOk()->assertJsonPath('new_email', 'new@example.test');

        // resend({ type: 'email_change', email }) mails one more link; the route is
        // public, so the first link keeps working (SensitiveAccountChangesTest).
        $this->anon('POST', '/auth/v1/resend', ['email' => $oldEmail, 'type' => 'email_change'])->assertOk()->assertExactJson([]);
        Notification::assertSentOnDemandTimes(EmailChangeNotification::class, 2);

        $latest = null;
        Notification::assertSentOnDemand(EmailChangeNotification::class, function (EmailChangeNotification $mail) use (&$latest, $url): bool {
            if ($mail->url !== $url) {
                $latest = $mail->url;
            }

            return true;
        });
        parse_str((string) parse_url((string) $latest, PHP_URL_QUERY), $query);

        $this->anon('POST', '/auth/v1/otp', ['email' => $oldEmail])->assertOk();
        $oldLink = $this->magicToken($user);

        // verifyOtp({ email, token, type: 'email_change' }): the address must be the new one.
        $this->anon('POST', '/auth/v1/verify', ['type' => 'email_change', 'email' => $oldEmail, 'token' => $query['token']])->assertStatus(401);
        // The address changes and nobody is signed in: the answer is the user, without tokens.
        $this->anon('POST', '/auth/v1/verify', ['type' => 'email_change', 'email' => 'new@example.test', 'token' => $query['token']])
            ->assertOk()
            ->assertJsonStructure(['user' => self::USER_KEYS])
            ->assertJsonMissingPath('access_token')
            ->assertJsonMissingPath('refresh_token')
            ->assertJsonPath('user.email', 'new@example.test');
        // The session that asked for the change ended with it.
        $this->as($token, 'GET', '/auth/v1/user')->assertStatus(401);

        $this->assertSame('new@example.test', $user->fresh()->email);
        $this->assertNotNull($user->fresh()->email_verified_at);
        // The magic link mailed to the former address died with it.
        $this->anon('POST', '/auth/v1/verify', ['type' => 'magiclink', 'token_hash' => $oldLink])->assertStatus(401);
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'email_changed']);
        $this->anon('POST', '/auth/v1/verify', ['type' => 'email_change', 'email' => 'new@example.test', 'token' => $query['token']])->assertStatus(401);
    }

    public function test_a_new_phone_number_must_be_verified_again(): void
    {
        $user = $this->makeUser();
        $user->forceFill(['phone' => '+33612345678', 'phone_verified_at' => now()])->save();
        $token = $this->tokenLogin($user)['token'];

        $this->as($token, 'PUT', '/auth/v1/user', ['phone' => '06 12 34 56 78'])
            ->assertStatus(422)->assertJsonPath('code', 'invalid_phone');
        $this->as($token, 'PUT', '/auth/v1/user', ['phone' => '+33 6 12 34 56 78'])
            ->assertOk()->assertJsonPath('phone', '+33612345678');
        $this->assertNotNull($user->fresh()->phone_verified_at, 'the same number stays verified');

        $this->as($token, 'PUT', '/auth/v1/user', ['phone' => '+33698765432'])
            ->assertOk()
            ->assertJsonPath('phone', '+33698765432')
            ->assertJsonPath('phone_confirmed_at', null);
        $this->assertNull($user->fresh()->phone_verified_at);
    }

    // ------------------------------------------------------------------
    // Access token, GET /settings, GET /health, errors
    // ------------------------------------------------------------------

    public function test_the_access_token_carries_the_gotrue_claims_and_stays_small(): void
    {
        $user = $this->makeUser('admin');
        $user->forceFill(['phone' => '+33612345678', 'raw_app_meta_data' => ['tenant' => 't-1', 'roles' => ['root'], 'provider' => 'forged']])->save();

        $login = $this->tokenLogin($user);
        $claims = app(Jwt::class)->decode($login['token']);

        // What was there stays.
        foreach (['iss', 'aud', 'sub', 'role', 'email', 'session_id', 'aal', 'iat', 'exp', 'jti'] as $claim) {
            $this->assertArrayHasKey($claim, $claims, $claim);
        }
        $this->assertSame('+33612345678', $claims['phone']);
        $this->assertFalse($claims['is_anonymous']);
        $this->assertSame([], $claims['user_metadata']);
        // The computed keys win over what is stored.
        $this->assertSame(['provider' => 'email', 'providers' => ['email'], 'roles' => ['admin'], 'tenant' => 't-1'], $claims['app_metadata']);
        $this->assertSame('password', $claims['amr'][0]['method']);
        $this->assertSame(AuthSession::query()->findOrFail($claims['session_id'])->created_at->getTimestamp(), $claims['amr'][0]['timestamp']);
        $this->assertLessThan(1200, strlen($login['token']));

        $this->assertSame('t-1', $login['response']['user']['app_metadata']['tenant']);
    }

    public function test_settings_and_health_are_public_and_carry_no_secret(): void
    {
        config(['services.github' => ['client_id' => 'id', 'client_secret' => 'top-secret'], 'supabase-auth.external.providers' => ['github'], 'supabase-auth.sms.driver' => 'log']);
        app(AuthSettings::class)->update([AuthSettings::SMS_ENABLED => false]);

        $settings = $this->anon('GET', '/auth/v1/settings')
            ->assertOk()
            ->assertJsonStructure(['external' => ['email', 'phone'], 'disable_signup', 'mailer_autoconfirm', 'phone_autoconfirm', 'sms_provider'])
            ->assertJsonPath('external.email', true)
            ->assertJsonPath('external.phone', false)
            ->assertJsonPath('disable_signup', false)
            ->assertJsonPath('mailer_autoconfirm', false)
            ->assertJsonPath('phone_autoconfirm', false)
            ->assertJsonPath('sms_provider', '');
        $this->assertIsBool($settings->json('external.github'));
        $this->assertStringNotContainsString('top-secret', (string) $settings->getContent());

        app(AuthSettings::class)->update([AuthSettings::SIGNUP_ENABLED => false, AuthSettings::SMS_ENABLED => true]);
        $this->anon('GET', '/auth/v1/settings')
            ->assertOk()
            ->assertJsonPath('disable_signup', true)
            ->assertJsonPath('external.phone', true)
            ->assertJsonPath('sms_provider', 'log');

        $this->getJson('/auth/v1/health')->assertOk()->assertJsonStructure(['name', 'version', 'description']);
    }

    public function test_every_error_carries_the_fields_of_gotrue_next_to_those_of_the_project(): void
    {
        $user = $this->makeUser();

        // No credential at all.
        $this->getJson('/auth/v1/user')
            ->assertStatus(401)
            ->assertJsonPath('error_code', 'no_authorization')
            ->assertJsonStructure(['message', 'msg', 'error', 'error_description']);

        // A refresh token nobody issued, then one already used.
        $this->anon('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => 'unknown'])
            ->assertStatus(400)
            ->assertJsonPath('code', 'invalid_grant')
            ->assertJsonPath('error_code', 'refresh_token_not_found');

        $login = $this->tokenLogin($user);
        $this->anon('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $login['refresh']])->assertOk();
        $this->travel(30)->seconds();
        $this->anon('POST', '/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $login['refresh']])
            ->assertStatus(401)
            ->assertJsonPath('error_code', 'refresh_token_already_used');

        // The API never claims the GoTrue API version: supabase-js then reads `error_code`, not `code`.
        $response = $this->anon('POST', '/auth/v1/token?grant_type=password', ['email' => $user->email, 'password' => 'wrong']);
        $response->assertStatus(400)->assertJsonPath('error_code', 'invalid_credentials');
        $this->assertFalse($response->headers->has('X-Supabase-Api-Version'));

        // A successful answer is left alone.
        $this->anon('GET', '/auth/v1/health')->assertOk()->assertJsonMissingPath('error_code');
    }
}
