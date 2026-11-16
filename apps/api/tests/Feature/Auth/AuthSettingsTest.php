<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use BenBjurstrom\Otpz\Enums\OtpStatus;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Socialite\Facades\Socialite;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Models\MfaFactor;
use SupabaseLaravel\Auth\Services\AuditLogger;
use SupabaseLaravel\Auth\Services\Totp;
use SupabaseLaravel\Auth\Settings\AuthSettings;

/**
 * GET / PUT /auth/v1/admin/settings, the "General configuration" page of the
 * Supabase dashboard (https://supabase.com/docs/guides/auth/general-configuration):
 * administrators only, validated, stored in auth_settings (cached) and
 * honoured by the very next request.
 */
class AuthSettingsTest extends AuthTestCase
{
    private const URI = '/auth/v1/admin/settings';

    /** @var array<string, mixed> the browser of the account under test (a guest at first) */
    private array $device = ['jar' => []];

    /**
     * A real browser login: the update needs a session authenticated
     * recently (`auth.reauth`), which a faked guard does not have.
     */
    private function actAs(User $user): void
    {
        $this->device = $this->browserLogin($user);
    }

    private function read(): TestResponse
    {
        return $this->send($this->device, 'GET', self::URI);
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function write(array $values, string $method = 'PUT'): TestResponse
    {
        return $this->send($this->device, $method, self::URI, $values);
    }

    /**
     * @param  array<string, string>  $payload
     */
    private function register(array $payload): TestResponse
    {
        $guest = ['jar' => []];

        return $this->send($guest, 'POST', '/api/register', $payload);
    }

    /**
     * @return array<string, string>
     */
    private function registration(string $password, string $email = 'ada@example.test'): array
    {
        return [
            'first_name' => 'Ada',
            'last_name' => 'Lovelace',
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
        ];
    }

    public function test_a_guest_and_a_member_are_refused(): void
    {
        $this->read()->assertUnauthorized();
        $this->write(['signup_enabled' => false])->assertUnauthorized();

        $this->actAs($this->makeUser('user'));

        $this->read()->assertForbidden();
        $this->write(['signup_enabled' => false])->assertForbidden();
        $this->write(['password_min_length' => 8], 'PATCH')->assertForbidden();

        $this->assertSame(0, DB::table('auth_settings')->count());
        $this->assertTrue(app(AuthSettings::class)->signupEnabled());
    }

    public function test_a_blocked_administrator_is_refused(): void
    {
        $admin = $this->makeUser('admin');
        $this->actAs($admin);
        $admin->forceFill(['is_blocked' => true])->save();

        // Blocking revokes the sessions of the account (401) and the route
        // refuses a blocked account anyway (403): refused either way.
        $this->assertContains($this->write(['signup_enabled' => false])->status(), [401, 403]);
        $this->assertSame(0, DB::table('auth_settings')->count());
    }

    public function test_an_administrator_whose_second_factor_is_pending_is_refused(): void
    {
        $admin = $this->makeUser('admin');
        $admin->forceFill(['otp_enabled' => true])->save();
        $this->actAs($admin);

        $this->read()->assertForbidden()->assertJsonPath('otp_required', true);
        $this->write(['signup_enabled' => false])->assertForbidden();
        $this->assertSame(0, DB::table('auth_settings')->count());
    }

    public function test_an_administrator_reads_the_defaults_of_the_config(): void
    {
        $this->actAs($this->makeUser('admin'));

        $this->read()
            ->assertOk()
            ->assertJsonPath('data.signup_enabled', true)
            ->assertJsonPath('data.password_min_length', 12)
            ->assertJsonPath('data.mfa_required_for_admins', false)
            ->assertJsonPath('data.jwt_ttl_seconds', (int) config('supabase-auth.jwt.ttl_seconds'))
            ->assertJsonPath('data.external_providers', [])
            ->assertJsonPath('meta.overridden', [])
            ->assertJsonPath('meta.defaults.password_min_length', 12);
    }

    public function test_the_values_are_validated(): void
    {
        $this->actAs($this->makeUser('admin'));

        $this->write([
            'signup_enabled' => 'maybe',
            'password_min_length' => 4,
            'jwt_ttl_seconds' => 10,
            'refresh_ttl_minutes' => 0,
            'external_providers' => ['not-configured'],
        ])->assertStatus(422)->assertJsonValidationErrors([
            'signup_enabled', 'password_min_length', 'jwt_ttl_seconds', 'refresh_ttl_minutes', 'external_providers.0',
        ]);

        // The maximum lifetime of a session cannot be shorter than its idle timeout.
        $this->write(['session_idle_minutes' => 120, 'session_max_minutes' => 60])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['session_max_minutes']);

        $this->assertSame(0, DB::table('auth_settings')->count());
    }

    public function test_only_a_provider_with_credentials_can_be_enabled(): void
    {
        config(['services.acme' => ['client_id' => 'id', 'client_secret' => 'x', 'redirect' => 'https://app.test/cb']]);
        $this->actAs($this->makeUser('admin'));

        $this->read()->assertOk()->assertJsonPath('meta.available_providers', ['acme']);

        $this->write(['external_providers' => ['acme']])
            ->assertOk()
            ->assertJsonPath('data.external_providers', ['acme'])
            ->assertJsonPath('meta.overridden', ['external_providers']);

        $this->assertSame(['acme'], config('supabase-auth.external.providers'));
    }

    public function test_every_supported_provider_is_listed_with_its_state_and_no_credential(): void
    {
        config([
            'supabase-auth.external.supported' => ['google', 'github'],
            'services.github' => ['client_id' => 'gh-client-id', 'client_secret' => 'gh-secret', 'redirect' => 'https://app.test/cb'],
            'services.google' => ['client_id' => null, 'client_secret' => null, 'redirect' => null],
        ]);
        $this->actAs($this->makeUser('admin'));

        $response = $this->read()->assertOk()
            ->assertJsonPath('meta.available_providers', ['github'])
            ->assertJsonPath('meta.socialite_installed', class_exists(Socialite::class))
            ->assertJsonPath('meta.providers', [
                [
                    'name' => 'github',
                    'configured' => true,
                    'enabled' => false,
                    'env' => ['GITHUB_CLIENT_ID', 'GITHUB_CLIENT_SECRET', 'GITHUB_REDIRECT_URI'],
                ],
                [
                    'name' => 'google',
                    'configured' => false,
                    'enabled' => false,
                    'env' => ['GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET', 'GOOGLE_REDIRECT_URI'],
                ],
            ]);

        $this->assertStringNotContainsString('gh-client-id', (string) $response->getContent());
        $this->assertStringNotContainsString('gh-secret', (string) $response->getContent());

        $this->write(['external_providers' => ['github']])
            ->assertOk()
            ->assertJsonPath('meta.providers.0.enabled', true)
            ->assertJsonPath('meta.providers.1.enabled', false);

        // A provider without credentials stays refused.
        $this->write(['external_providers' => ['google']])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['external_providers.0']);
    }

    public function test_the_default_list_of_supported_providers_is_shown_unconfigured(): void
    {
        $this->actAs($this->makeUser('admin'));

        $names = array_column((array) $this->read()->assertOk()->json('meta.providers'), 'name');

        foreach (['apple', 'facebook', 'github', 'gitlab', 'google', 'linkedin', 'microsoft'] as $name) {
            $this->assertContains($name, $names);
        }
    }

    public function test_a_partial_update_is_stored_audited_and_keeps_the_other_keys(): void
    {
        $admin = $this->makeUser('admin');
        $this->actAs($admin);

        $this->write(['session_idle_minutes' => 30, 'session_max_minutes' => null])
            ->assertOk()
            ->assertJsonPath('data.session_idle_minutes', 30)
            ->assertJsonPath('data.session_max_minutes', null)
            ->assertJsonPath('data.password_min_length', 12);

        $this->assertDatabaseHas('auth_settings', ['key' => 'session_idle_minutes', 'updated_by' => $admin->id]);
        $this->assertDatabaseMissing('auth_settings', ['key' => 'password_min_length']);
        $this->assertSame(1, DB::table('auth_audit_log')->where('event', AuditLogger::SETTINGS_UPDATED)->where('user_id', $admin->id)->count());

        $this->read()->assertOk()->assertJsonPath('data.session_idle_minutes', 30);
    }

    public function test_closing_the_sign_ups_is_honoured_by_the_next_request(): void
    {
        $admin = $this->makeUser('admin');
        $this->actAs($admin);
        $this->write(['signup_enabled' => false])->assertOk()->assertJsonPath('data.signup_enabled', false);

        $this->register($this->registration('Abcdefgh-12!'))
            ->assertForbidden()
            ->assertJsonPath('code', 'signup_disabled');
        $this->assertDatabaseMissing('users', ['email' => 'ada@example.test']);

        $this->write(['signup_enabled' => true])->assertOk();

        $this->register($this->registration('Abcdefgh-12!'))->assertCreated();
    }

    public function test_the_password_length_is_honoured_by_the_next_request(): void
    {
        $this->actAs($this->makeUser('admin'));
        $this->write(['password_min_length' => 16])->assertOk();

        $this->register($this->registration('Abcdefgh-12!'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
        $this->register($this->registration('Abcdefgh-12!-3456'))->assertCreated();
    }

    public function test_a_stored_value_overrides_a_fresh_config_and_is_read_from_the_cache(): void
    {
        $settings = app(AuthSettings::class);
        $settings->update(['jwt_ttl_seconds' => 120]);

        // A new process starts from the config defaults...
        config(['supabase-auth.jwt.ttl_seconds' => 3600]);
        $user = $this->makeUser();

        // ...and the first middleware of the `api` group applies the stored value.
        $login = $this->tokenLogin($user);
        $this->assertLessThanOrEqual(120, $login['response']['expires_in']);
        $this->assertSame(120, config('supabase-auth.jwt.ttl_seconds'));

        // The rows are cached: a write that bypasses the service is not seen
        // until the cache is flushed (update() does it).
        DB::table('auth_settings')->where('key', 'jwt_ttl_seconds')->update(['value' => '600']);
        $this->assertSame(120, $settings->get('jwt_ttl_seconds'));
        $settings->flush();
        $this->assertSame(600, $settings->get('jwt_ttl_seconds'));
    }

    public function test_the_sign_in_methods_are_switched_on_from_the_settings_and_shown_to_guests(): void
    {
        config(['supabase-auth.webauthn.enabled' => false, 'supabase-auth.sms.enabled' => false, 'supabase-auth.sso.enabled' => false]);

        $this->getJson('/api/settings')->assertOk()->assertJsonPath('sign_in_methods', ['passkey' => false, 'sms' => false, 'sso' => false]);

        $this->actAs($this->makeUser('admin'));
        $this->write(['passkeys_enabled' => true, 'sms_enabled' => true, 'sso_enabled' => true])
            ->assertOk()
            ->assertJsonPath('data.sso_enabled', true);

        $this->assertTrue((bool) config('supabase-auth.sso.enabled'));
        $this->assertTrue((bool) config('supabase-auth.sms.enabled'));
        $this->getJson('/api/settings')->assertOk()->assertJsonPath('sign_in_methods', ['passkey' => true, 'sms' => true, 'sso' => true]);
    }

    public function test_mfa_required_for_administrators_gates_their_next_login_only(): void
    {
        $admin = $this->makeUser('admin');
        $member = $this->makeUser('user');

        $this->assertFalse($this->browserLogin($admin)['otp_required']);

        $this->actAs($admin);
        $this->write(['mfa_required_for_admins' => true])->assertOk();

        $device = $this->browserLogin($admin);
        $this->assertTrue($device['otp_required'], 'an administrator without a factor gets the e-mailed code');
        $this->send($device, 'GET', self::URI)->assertStatus(403);

        $this->verifyEmailOtp($device, $admin)->assertOk();
        $this->send($device, 'GET', self::URI)->assertOk()->assertJsonPath('data.mfa_required_for_admins', true);

        $this->assertFalse($this->browserLogin($member)['otp_required']);
    }

    public function test_the_update_needs_a_recent_authentication(): void
    {
        $admin = $this->makeUser('admin');
        $this->actAs($admin);

        // A session opened a while ago (stolen cookie, unattended browser)
        // reads the settings but cannot weaken them.
        $this->travel(10)->minutes();
        $this->read()->assertOk();
        $this->write(['signup_enabled' => false])
            ->assertStatus(403)
            ->assertJsonPath('reauthentication_required', true);
        $this->write(['mfa_required_for_admins' => false], 'PATCH')->assertStatus(403);
        $this->assertSame(0, DB::table('auth_settings')->count());
        $this->assertTrue(app(AuthSettings::class)->signupEnabled());

        $this->send($this->device, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->write(['signup_enabled' => false])->assertOk()->assertJsonPath('data.signup_enabled', false);
    }

    public function test_a_reset_removes_the_override_and_gives_the_config_value_back(): void
    {
        $admin = $this->makeUser('admin');
        $this->actAs($admin);

        $this->write(['password_min_length' => 16, 'jwt_ttl_seconds' => 120])->assertOk();
        $this->assertEqualsCanonicalizing(['password_min_length', 'jwt_ttl_seconds'], $this->read()->json('meta.overridden'));

        $this->write(['reset' => ['not_a_setting']])->assertStatus(422)->assertJsonValidationErrors(['reset.0']);

        // A key sent with a value and listed in `reset` is reset.
        $this->write(['reset' => ['password_min_length'], 'password_min_length' => 20])
            ->assertOk()
            ->assertJsonPath('data.password_min_length', 12)
            ->assertJsonPath('data.jwt_ttl_seconds', 120)
            ->assertJsonPath('meta.overridden', ['jwt_ttl_seconds']);

        $this->assertDatabaseMissing('auth_settings', ['key' => 'password_min_length']);
        $this->assertDatabaseHas('auth_settings', ['key' => 'jwt_ttl_seconds']);
        $this->assertSame(12, config('supabase-auth.settings.password_min_length'));
        $this->assertSame(2, DB::table('auth_audit_log')->where('event', AuditLogger::SETTINGS_UPDATED)->count());

        // The config (.env) applies again: 12 characters are enough.
        $this->register($this->registration('Abcdefgh-12!'))->assertCreated();
        $this->read()->assertOk()->assertJsonPath('data.password_min_length', 12);
    }

    /**
     * "MFA required for administrators" offers the e-mailed code to an
     * administrator WITHOUT a factor only: one that enrolled an
     * authenticator must not be downgraded to "password + mailbox".
     */
    public function test_the_email_code_does_not_replace_the_authenticator_of_an_administrator(): void
    {
        $admin = $this->makeUser('admin');
        $secret = $this->enrollTotp($admin);
        $factorId = MfaFactor::query()->where('user_id', $admin->id)->sole()->id;
        app(AuthSettings::class)->update(['mfa_required_for_admins' => true]);

        $thief = $this->browserLogin($admin);
        $this->assertTrue($thief['otp_required']);

        $this->send($thief, 'POST', '/api/send-otp')->assertStatus(403)->assertJsonPath('email_otp_enabled', false);
        $this->assertSame(0, $admin->otps()->count(), 'no code was e-mailed');

        $otp = $admin->otps()->create(['code' => '12345', 'status' => OtpStatus::ACTIVE, 'ip_address' => '127.0.0.1']);
        $this->send($thief, 'POST', '/api/verify-otp', ['otp_id' => $otp->id, 'code' => '12345'])->assertStatus(403);

        $this->send($thief, 'GET', self::URI)->assertStatus(403);
        $this->assertSame(0, AuthSession::query()->where('user_id', $admin->id)->active()->where('aal', 'aal2')->count());

        // The authenticator still elevates the session.
        $challenge = $this->send($thief, 'POST', '/auth/v1/factors/'.$factorId.'/challenge')->assertCreated()->json('id');
        $this->send($thief, 'POST', '/auth/v1/factors/'.$factorId.'/verify', ['challenge_id' => $challenge, 'code' => Totp::fromConfig()->code($secret)])
            ->assertOk()
            ->assertJsonPath('aal', 'aal2');
        $this->send($thief, 'GET', self::URI)->assertOk();
    }

    private function enrollTotp(User $user): string
    {
        $api = $this->tokenDevice($this->tokenLogin($user, 'setup')['token']);
        $enrolled = $this->send($api, 'POST', '/auth/v1/factors', ['factor_type' => 'totp'])->assertCreated()->json();
        $this->send($api, 'POST', '/auth/v1/factors/'.$enrolled['id'].'/verify', ['code' => Totp::fromConfig()->code($enrolled['totp']['secret'])])->assertOk();
        $this->send($api, 'POST', '/auth/v1/logout')->assertOk();
        // A TOTP code is accepted once: the next one belongs to a later step.
        $this->travel(90)->seconds();

        return $enrolled['totp']['secret'];
    }
}
