<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use SupabaseLaravel\Auth\Services\AuditLogger;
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

    private function actAs(User $user): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($user);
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
        $this->getJson(self::URI)->assertUnauthorized();
        $this->putJson(self::URI, ['signup_enabled' => false])->assertUnauthorized();

        $this->actAs($this->makeUser('user'));

        $this->getJson(self::URI)->assertForbidden();
        $this->putJson(self::URI, ['signup_enabled' => false])->assertForbidden();
        $this->patchJson(self::URI, ['password_min_length' => 8])->assertForbidden();

        $this->assertSame(0, DB::table('auth_settings')->count());
        $this->assertTrue(app(AuthSettings::class)->signupEnabled());
    }

    public function test_a_blocked_administrator_is_refused(): void
    {
        $admin = $this->makeUser('admin');
        $admin->forceFill(['is_blocked' => true])->save();
        $this->actAs($admin);

        $this->putJson(self::URI, ['signup_enabled' => false])->assertForbidden();
        $this->assertSame(0, DB::table('auth_settings')->count());
    }

    public function test_an_administrator_reads_the_defaults_of_the_config(): void
    {
        $this->actAs($this->makeUser('admin'));

        $this->getJson(self::URI)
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

        $this->putJson(self::URI, [
            'signup_enabled' => 'maybe',
            'password_min_length' => 4,
            'jwt_ttl_seconds' => 10,
            'refresh_ttl_minutes' => 0,
            'external_providers' => ['not-configured'],
        ])->assertStatus(422)->assertJsonValidationErrors([
            'signup_enabled', 'password_min_length', 'jwt_ttl_seconds', 'refresh_ttl_minutes', 'external_providers.0',
        ]);

        // The maximum lifetime of a session cannot be shorter than its idle timeout.
        $this->putJson(self::URI, ['session_idle_minutes' => 120, 'session_max_minutes' => 60])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['session_max_minutes']);

        $this->assertSame(0, DB::table('auth_settings')->count());
    }

    public function test_only_a_provider_with_credentials_can_be_enabled(): void
    {
        config(['services.acme' => ['client_id' => 'id', 'client_secret' => 'x', 'redirect' => 'https://app.test/cb']]);
        $this->actAs($this->makeUser('admin'));

        $this->getJson(self::URI)->assertOk()->assertJsonPath('meta.available_providers', ['acme']);

        $this->putJson(self::URI, ['external_providers' => ['acme']])
            ->assertOk()
            ->assertJsonPath('data.external_providers', ['acme'])
            ->assertJsonPath('meta.overridden', ['external_providers']);

        $this->assertSame(['acme'], config('supabase-auth.external.providers'));
    }

    public function test_a_partial_update_is_stored_audited_and_keeps_the_other_keys(): void
    {
        $admin = $this->makeUser('admin');
        $this->actAs($admin);

        $this->putJson(self::URI, ['session_idle_minutes' => 30, 'session_max_minutes' => null])
            ->assertOk()
            ->assertJsonPath('data.session_idle_minutes', 30)
            ->assertJsonPath('data.session_max_minutes', null)
            ->assertJsonPath('data.password_min_length', 12);

        $this->assertDatabaseHas('auth_settings', ['key' => 'session_idle_minutes', 'updated_by' => $admin->id]);
        $this->assertDatabaseMissing('auth_settings', ['key' => 'password_min_length']);
        $this->assertSame(1, DB::table('auth_audit_log')->where('event', AuditLogger::SETTINGS_UPDATED)->where('user_id', $admin->id)->count());

        $this->getJson(self::URI)->assertOk()->assertJsonPath('data.session_idle_minutes', 30);
    }

    public function test_closing_the_sign_ups_is_honoured_by_the_next_request(): void
    {
        $admin = $this->makeUser('admin');
        $this->actAs($admin);
        $this->putJson(self::URI, ['signup_enabled' => false])->assertOk()->assertJsonPath('data.signup_enabled', false);

        $this->postJson('/api/register', $this->registration('Abcdefgh-12!'))
            ->assertForbidden()
            ->assertJsonPath('code', 'signup_disabled');
        $this->assertDatabaseMissing('users', ['email' => 'ada@example.test']);

        $this->putJson(self::URI, ['signup_enabled' => true])->assertOk();

        $this->postJson('/api/register', $this->registration('Abcdefgh-12!'))->assertCreated();
    }

    public function test_the_password_length_is_honoured_by_the_next_request(): void
    {
        $this->actAs($this->makeUser('admin'));
        $this->putJson(self::URI, ['password_min_length' => 16])->assertOk();

        $this->postJson('/api/register', $this->registration('Abcdefgh-12!'))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['password']);
        $this->postJson('/api/register', $this->registration('Abcdefgh-12!-3456'))->assertCreated();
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

    public function test_mfa_required_for_administrators_gates_their_next_login_only(): void
    {
        $admin = $this->makeUser('admin');
        $member = $this->makeUser('user');

        $this->assertFalse($this->browserLogin($admin)['otp_required']);

        $this->actAs($admin);
        $this->putJson(self::URI, ['mfa_required_for_admins' => true])->assertOk();

        $device = $this->browserLogin($admin);
        $this->assertTrue($device['otp_required'], 'an administrator without a factor gets the e-mailed code');
        $this->send($device, 'GET', self::URI)->assertStatus(403);

        $this->verifyEmailOtp($device, $admin)->assertOk();
        $this->send($device, 'GET', self::URI)->assertOk()->assertJsonPath('data.mfa_required_for_admins', true);

        $this->assertFalse($this->browserLogin($member)['otp_required']);
    }
}
