<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use SupabaseLaravel\Auth\Notifications\EmailChangeNotification;
use SupabaseLaravel\Auth\Services\Jwt;
use SupabaseLaravel\Auth\Settings\AuthSettings;

/**
 * Anonymous users (supabase-js `signInAnonymously`): POST /auth/v1/signup
 * without an e-mail or a phone, once an administrator allowed it, then the
 * conversion to a permanent account by linking an address.
 */
class AnonymousSignInTest extends AuthTestCase
{
    private const NEW_PASSWORD = 'Zk9!vQ2#Lm7@xR4w';

    public function test_anonymous_sign_ins_are_refused_until_an_administrator_allows_them(): void
    {
        $this->postJson('/auth/v1/signup', ['data' => [], 'gotrue_meta_security' => []])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'anonymous_provider_disabled')
            ->assertJsonPath('msg', 'Anonymous sign-ins are disabled');
        $this->getJson('/auth/v1/settings')->assertOk()->assertJsonPath('external.anonymous_users', false);
        $this->assertSame(0, User::query()->count());

        app(AuthSettings::class)->update([AuthSettings::ANONYMOUS_SIGN_INS => true]);
        $this->getJson('/auth/v1/settings')->assertOk()->assertJsonPath('external.anonymous_users', true);

        // "Allow new users to sign up" turned off closes them too.
        app(AuthSettings::class)->update([AuthSettings::SIGNUP_ENABLED => false]);
        $this->postJson('/auth/v1/signup', [])->assertStatus(403)->assertJsonPath('error_code', 'signup_disabled');
        $this->assertSame(0, User::query()->count());
    }

    public function test_an_administrator_allows_them_from_the_settings(): void
    {
        $device = $this->browserLogin($this->makeUser('admin'));

        $this->send($device, 'PUT', '/auth/v1/admin/settings', [AuthSettings::ANONYMOUS_SIGN_INS => 'maybe'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(AuthSettings::ANONYMOUS_SIGN_INS);
        $this->send($device, 'PUT', '/auth/v1/admin/settings', [AuthSettings::ANONYMOUS_SIGN_INS => true])
            ->assertOk()
            ->assertJsonPath('data.'.AuthSettings::ANONYMOUS_SIGN_INS, true)
            ->assertJsonPath('meta.defaults.'.AuthSettings::ANONYMOUS_SIGN_INS, false);

        $this->postJson('/auth/v1/signup', [])->assertOk()->assertJsonPath('user.is_anonymous', true);
    }

    public function test_an_anonymous_user_counts_against_the_limit_of_accounts_of_the_project(): void
    {
        app(AuthSettings::class)->update([AuthSettings::ANONYMOUS_SIGN_INS => true]);
        config(['projects.current_limits.max_users' => User::query()->count()]);

        $this->postJson('/auth/v1/signup', [])->assertStatus(403)->assertJsonPath('code', 'project_limit_reached');
        $this->assertSame(0, User::query()->where('is_anonymous', true)->count());
    }

    public function test_an_anonymous_sign_in_opens_a_session_whose_token_says_so(): void
    {
        $session = $this->signInAnonymously(['theme' => 'dark']);

        $session->assertJsonStructure(['access_token', 'refresh_token', 'expires_in', 'expires_at', 'token_type', 'user'])
            ->assertJsonPath('user.is_anonymous', true)
            ->assertJsonPath('user.email', null)
            ->assertJsonPath('user.identities', [])
            ->assertJsonPath('user.user_metadata.theme', 'dark')
            ->assertJsonPath('user.email_confirmed_at', null)
            ->assertJsonMissingPath('user.app_metadata.provider');

        $claims = app(Jwt::class)->decode((string) $session->json('access_token'));
        $this->assertTrue($claims['is_anonymous']);
        $this->assertSame('authenticated', $claims['role']);
        $this->assertSame('anonymous', $claims['amr'][0]['method']);

        $user = User::query()->sole();
        $this->assertTrue((bool) $user->is_anonymous);
        $this->assertNull($user->email);
        $this->assertNull($user->password);
        $this->assertFalse($user->hasRole('user'));
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'signup']);

        $device = $this->tokenDevice((string) $session->json('access_token'));
        $this->send($device, 'GET', '/auth/v1/user')->assertOk()->assertJsonPath('is_anonymous', true)->assertJsonPath('id', $user->id);

        $refreshed = $this->postJson('/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $session->json('refresh_token')])
            ->assertOk()
            ->assertJsonPath('user.is_anonymous', true);
        $this->assertTrue(app(Jwt::class)->decode((string) $refreshed->json('access_token'))['is_anonymous']);

        // Two anonymous users: no address, no clash.
        $this->signInAnonymously();
        $this->assertSame(2, User::query()->where('is_anonymous', true)->count());
    }

    public function test_the_default_role_of_an_anonymous_user_is_never_an_administrator_one(): void
    {
        config(['supabase-auth.anonymous.default_role' => 'admin']);
        $this->signInAnonymously();
        $this->assertFalse(User::query()->sole()->hasRole('admin'));

        config(['supabase-auth.anonymous.default_role' => 'user']);
        $id = $this->signInAnonymously()->json('user.id');
        $this->assertTrue(User::query()->findOrFail($id)->hasRole('user'));
    }

    public function test_anonymous_sign_ins_have_a_limit_per_address(): void
    {
        config(['supabase-auth.rate_limits.anonymous_sign_ins_per_ip_per_hour' => 2]);

        $this->signInAnonymously();
        $this->signInAnonymously();
        $this->postJson('/auth/v1/signup', [])->assertStatus(429)->assertJsonPath('error_code', 'over_request_rate_limit');
        $this->assertSame(2, User::query()->count());
    }

    public function test_linking_an_address_converts_the_account_once_the_link_is_followed(): void
    {
        $session = $this->signInAnonymously();
        $device = $this->tokenDevice((string) $session->json('access_token'));
        $user = User::query()->sole();

        // GoTrue: a password alone does not convert an anonymous user.
        $this->send($device, 'PUT', '/auth/v1/user', ['password' => self::NEW_PASSWORD])
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'validation_failed')
            ->assertJsonPath('msg', 'Updating password of an anonymous user without an email or phone is not allowed');

        // Long after the sign-in: nothing to reauthenticate with, no reauthentication asked.
        $this->travel(2)->hours();
        $session = $this->postJson('/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $session->json('refresh_token')])->assertOk();
        $device = $this->tokenDevice((string) $session->json('access_token'));

        $this->send($device, 'PUT', '/auth/v1/user', ['email' => 'Ada@Example.test', 'password' => self::NEW_PASSWORD])
            ->assertOk()
            ->assertJsonPath('new_email', 'ada@example.test')
            ->assertJsonPath('is_anonymous', true);

        $url = null;
        Notification::assertSentOnDemand(EmailChangeNotification::class, function (EmailChangeNotification $mail, array $channels, AnonymousNotifiable $notifiable) use (&$url): bool {
            $url = $mail->url;

            return $notifiable->routes['mail'] === 'ada@example.test';
        });
        parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

        $this->assertTrue((bool) $user->refresh()->is_anonymous);
        $this->assertNull($user->email);

        $this->postJson('/auth/v1/verify', ['type' => 'email_change', 'token' => $query['token'], 'email' => $query['email']])
            ->assertOk()
            ->assertJsonPath('user.is_anonymous', false)
            ->assertJsonPath('user.email', 'ada@example.test');

        $user->refresh();
        $this->assertFalse((bool) $user->is_anonymous);
        $this->assertNotNull($user->email_verified_at);

        // The anonymous session was the only proof of the account: it is kept.
        $refreshed = $this->postJson('/auth/v1/token?grant_type=refresh_token', ['refresh_token' => $session->json('refresh_token')])->assertOk();
        $this->assertFalse(app(Jwt::class)->decode((string) $refreshed->json('access_token'))['is_anonymous']);
        $this->assertSame('email', $refreshed->json('user.app_metadata.provider'));

        // And the password chosen with the address signs in.
        $this->postJson('/auth/v1/token?grant_type=password', ['email' => 'ada@example.test', 'password' => self::NEW_PASSWORD])
            ->assertOk()
            ->assertJsonPath('user.is_anonymous', false);
    }

    public function test_the_cleanup_command_deletes_the_old_anonymous_users_only(): void
    {
        $this->travel(-40)->days();
        $old = $this->signInAnonymously()->json('user.id');
        $regular = $this->makeUser();
        $this->travelBack();

        $this->travel(-5)->days();
        $recent = $this->signInAnonymously()->json('user.id');
        $this->travelBack();

        $this->artisan('supabase-auth:prune-anonymous', ['--dry-run' => true])->expectsOutputToContain('1 anonymous users would be deleted.')->assertSuccessful();
        $this->assertSame(3, User::query()->count());

        $this->artisan('supabase-auth:prune-anonymous')->assertSuccessful();
        $this->assertDatabaseMissing('users', ['id' => $old]);
        $this->assertDatabaseMissing('auth_sessions', ['user_id' => $old]);
        $this->assertDatabaseHas('users', ['id' => $recent]);
        $this->assertDatabaseHas('users', ['id' => $regular->id]);

        $this->artisan('supabase-auth:prune-anonymous', ['--days' => 3])->assertSuccessful();
        $this->assertDatabaseMissing('users', ['id' => $recent]);
        $this->assertDatabaseHas('users', ['id' => $regular->id]);

        $this->artisan('supabase-auth:prune-anonymous', ['--days' => 0])->assertFailed();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function signInAnonymously(array $data = []): TestResponse
    {
        app(AuthSettings::class)->update([AuthSettings::ANONYMOUS_SIGN_INS => true]);

        return $this->postJson('/auth/v1/signup', ['data' => $data, 'gotrue_meta_security' => []])->assertOk();
    }
}
