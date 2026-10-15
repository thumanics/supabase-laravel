<?php

namespace Tests\Feature\Auth;

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use SupabaseLaravel\Auth\Events\CustomizingAccessToken;
use SupabaseLaravel\Auth\Events\PasswordVerificationAttempt;
use SupabaseLaravel\Auth\Events\SessionStarted;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Notifications\MagicLinkNotification;
use SupabaseLaravel\Auth\Services\Hibp;
use SupabaseLaravel\Auth\Services\Jwt;

/**
 * HIBP k-anonymity check, reauthentication for sensitive actions, magic
 * links and the Laravel events mirroring the Supabase auth hooks.
 */
class PasswordHygieneTest extends AuthTestCase
{
    public function test_hibp_only_sends_the_hash_prefix_and_detects_a_breached_password(): void
    {
        config(['supabase-auth.hibp.enabled' => true]);

        $sha1 = strtoupper(sha1('password'));
        $prefix = substr($sha1, 0, 5);
        $suffix = substr($sha1, 5);

        Http::fake([
            'api.pwnedpasswords.com/range/'.$prefix => Http::response("0018A45C4D1DEF81644B54AB7F969B88D65:3\r\n{$suffix}:3861493\r\nFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFF:1"),
            'api.pwnedpasswords.com/range/*' => Http::response('ABCDEFABCDEFABCDEFABCDEFABCDEFABCDE:1'),
        ]);

        $hibp = app(Hibp::class);
        $this->assertTrue($hibp->isCompromised('password'));
        $this->assertFalse($hibp->isCompromised('a-very-unique-passphrase-9f3k'));

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/range/'.$prefix)
            && $request->hasHeader('Add-Padding', 'true')
            && ! str_contains($request->url(), $suffix));
    }

    public function test_registration_refuses_a_breached_password(): void
    {
        config(['supabase-auth.hibp.enabled' => true]);
        $sha1 = strtoupper(sha1('Password123!'));
        $breached = true;
        Http::fake(['api.pwnedpasswords.com/*' => function () use (&$breached, $sha1) {
            return Http::response($breached ? substr($sha1, 5).':10' : 'ABCDEFABCDEFABCDEFABCDEFABCDEFABCDE:1');
        }]);

        $this->postJson('/api/register', [
            'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!',
        ])->assertStatus(422)->assertJsonValidationErrors(['password']);

        $breached = false;
        $this->postJson('/api/register', [
            'first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => 'ada@example.com',
            'password' => 'Password123!', 'password_confirmation' => 'Password123!',
        ])->assertStatus(201);
    }

    public function test_hibp_fails_open_by_default_and_closed_on_demand(): void
    {
        config(['supabase-auth.hibp.enabled' => true]);
        Http::fake(['api.pwnedpasswords.com/*' => Http::response('', 503)]);

        $this->assertFalse(app(Hibp::class)->isCompromised('whatever'));

        config(['supabase-auth.hibp.fail_closed' => true]);
        $this->assertTrue(app(Hibp::class)->isCompromised('whatever'));

        config(['supabase-auth.hibp.enabled' => false]);
        $this->assertFalse(app(Hibp::class)->isCompromised('whatever'));
    }

    public function test_sensitive_actions_need_a_recent_authentication(): void
    {
        $user = $this->makeUser();
        $device = $this->browserLogin($user);

        $this->app['router']->post('/api/_sensitive', fn () => response()->json(['ok' => true]))
            ->middleware(['api', 'auth:sanctum', 'auth.reauth:5']);

        // Right after the login the password is fresh.
        $this->send($device, 'POST', '/api/_sensitive')->assertOk();

        $this->travel(6)->minutes();
        $this->send($device, 'POST', '/api/_sensitive')
            ->assertStatus(403)
            ->assertJsonPath('reauthentication_required', true)
            ->assertJsonPath('window_minutes', 5);

        $this->send($device, 'POST', '/auth/v1/reauthenticate', ['password' => 'wrong'])->assertStatus(401);
        $this->send($device, 'POST', '/api/_sensitive')->assertStatus(403);

        $this->send($device, 'POST', '/auth/v1/reauthenticate', ['password' => self::PASSWORD])->assertOk();
        $this->send($device, 'POST', '/api/_sensitive')->assertOk();
        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'reauthenticated']);

        // The window also closes again.
        $this->travel(6)->minutes();
        $this->send($device, 'POST', '/api/_sensitive')->assertStatus(403);
    }

    public function test_a_magic_link_signs_the_browser_in_once(): void
    {
        $user = $this->makeUser();

        // Unknown address: same answer, nothing sent.
        $this->postJson('/auth/v1/magiclink', ['email' => 'nobody@example.com'])->assertOk();
        Notification::assertNothingSent();

        $this->postJson('/auth/v1/magiclink', ['email' => $user->email])->assertOk();

        $url = null;
        Notification::assertSentTo($user, MagicLinkNotification::class, function (MagicLinkNotification $notification) use (&$url) {
            $url = $notification->url;

            return true;
        });
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertSame('magiclink', $query['type']);
        $this->assertDatabaseMissing('auth_one_time_tokens', ['token_hash' => $query['token']]);

        $browser = ['jar' => []];
        $this->send($browser, 'POST', '/auth/v1/verify', ['type' => 'magiclink', 'token' => 'forged', 'email' => $user->email])->assertStatus(401);
        $this->send($browser, 'POST', '/auth/v1/verify', ['type' => 'magiclink', 'token' => $query['token'], 'email' => 'other@example.com'])->assertStatus(401);

        $this->send($browser, 'POST', '/auth/v1/verify', ['type' => 'magiclink', 'token' => $query['token'], 'email' => $user->email])
            ->assertOk()
            ->assertJsonPath('user.email', $user->email);
        $this->send($browser, 'GET', '/api/user-menus')->assertOk();
        $this->send($browser, 'GET', '/api/authenticate')->assertOk()->assertJsonPath('user.email', $user->email);
        $this->assertSame(AuthSession::KIND_BROWSER, AuthSession::query()->where('user_id', $user->id)->sole()->kind);

        // Single use.
        $other = ['jar' => []];
        $this->send($other, 'POST', '/auth/v1/verify', ['type' => 'magiclink', 'token' => $query['token'], 'email' => $user->email])->assertStatus(401);

        $this->assertDatabaseHas('auth_audit_log', ['user_id' => $user->id, 'event' => 'magic_link_used']);
    }

    public function test_a_magic_link_used_by_a_token_client_gets_tokens(): void
    {
        $user = $this->makeUser();
        $this->postJson('/auth/v1/magiclink', ['email' => $user->email])->assertOk();

        $url = null;
        Notification::assertSentTo($user, MagicLinkNotification::class, function (MagicLinkNotification $n) use (&$url) {
            $url = $n->url;

            return true;
        });
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        $tokens = $this->postJson('/auth/v1/verify', ['type' => 'magiclink', 'token' => $query['token'], 'email' => $user->email])
            ->assertOk()
            ->json();
        $this->assertArrayHasKey('refresh_token', $tokens);

        $api = $this->tokenDevice($tokens['access_token']);
        $this->send($api, 'GET', '/api/user-menus')->assertOk();
    }

    public function test_the_supabase_hooks_have_laravel_events(): void
    {
        $user = $this->makeUser();

        Event::listen(CustomizingAccessToken::class, fn (CustomizingAccessToken $event) => $event->set('app_metadata', ['tenant' => 'acme']));
        $login = $this->tokenLogin($user);
        $this->assertSame(['tenant' => 'acme'], app(Jwt::class)->decode($login['token'])['app_metadata']);

        $started = 0;
        Event::listen(SessionStarted::class, function () use (&$started) {
            $started++;
        });
        $this->browserLogin($user);
        $this->assertSame(1, $started);

        // A risk engine refuses a valid password.
        Event::listen(PasswordVerificationAttempt::class, function (PasswordVerificationAttempt $event) {
            if ($event->valid) {
                $event->reject('Suspicious location');
            }
        });
        $this->json('POST', '/auth/v1/token?grant_type=password', ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertStatus(400)
            ->assertJsonPath('code', 'invalid_grant');
        $this->assertSame(1, AuthSession::query()->where('user_id', $user->id)->where('kind', 'token')->count());
    }
}
