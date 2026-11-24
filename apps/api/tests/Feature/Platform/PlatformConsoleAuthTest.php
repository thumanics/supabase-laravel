<?php

declare(strict_types=1);

namespace Tests\Feature\Platform;

use App\Http\Middleware\AuthenticatePlatform;
use App\Models\Platform\PlatformSession;
use App\Models\Platform\PlatformUser;
use App\Models\Platform\ProjectOperation;
use App\Models\User;
use App\Platform\Console\PlatformAuth;
use App\Platform\Console\PlatformAuthFailure;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use SupabaseLaravel\Auth\Services\Totp;

/**
 * Step 10: the administrators of the platform sign in on the console host
 * with a password and a mandatory TOTP code; nobody of a project gets in.
 */
class PlatformConsoleAuthTest extends PlatformApiTestCase
{
    private const EMAIL = 'root@platform.test';

    private const PASSWORD = 'a-long-password-of-the-tests';

    protected function setUp(): void
    {
        parent::setUp();

        // Codes depend on the clock: it only moves when a test says so.
        $this->freezeSecond();
    }

    private function admin(): PlatformUser
    {
        return $this->app->make(PlatformAuth::class)->createUser(self::EMAIL, 'Root', self::PASSWORD);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    private function console(string $method, string $path, array $data = [], ?string $cookie = null, array $headers = [], string $host = self::CONSOLE): TestResponse
    {
        // A fresh client state per call: no header or cookie of a previous one.
        $this->flushHeaders();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];
        $this->withCredentials();

        if ($cookie !== null) {
            $this->withUnencryptedCookie(AuthenticatePlatform::cookieName(), $cookie);
        }

        return $this->atHost($host)->withHeaders($headers)->json($method, '/platform/v1'.$path, $data);
    }

    private function code(PlatformUser $user, int $offset = 0): string
    {
        return (new Totp(6, 30, 1))->code((string) $user->refresh()->totp_secret, now()->getTimestamp() + $offset);
    }

    /**
     * Password, enrollment, code: the cookie and the CSRF token of a session.
     *
     * @return array{0: string, 1: string}
     */
    private function signIn(PlatformUser $user): array
    {
        $login = $this->console('POST', '/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertOk();
        $response = $this->console('POST', '/auth/totp', ['challenge' => $login->json('data.challenge'), 'code' => $this->code($user)])->assertOk();

        return [(string) $response->getCookie(AuthenticatePlatform::cookieName(), false)?->getValue(), (string) $response->json('data.csrf_token')];
    }

    public function test_the_command_creates_an_administrator_and_shows_the_password_once(): void
    {
        $this->assertSame(0, Artisan::call('platform:admin:create', ['email' => 'Ops@Platform.test', '--name' => 'Ops']));
        $output = Artisan::output();

        $user = PlatformUser::query()->where('email', 'ops@platform.test')->firstOrFail();
        $this->assertNull($user->totp_confirmed_at);
        $this->assertStringNotContainsString($user->password, $output);
        $this->assertNotSame('', $user->password);
        $this->assertTrue(password_get_info($user->password)['algo'] !== null, 'the password is stored hashed');

        preg_match('/store it now:\s+(\S+)/', $output, $shown);
        $this->console('POST', '/auth/login', ['email' => 'ops@platform.test', 'password' => $shown[1] ?? ''])->assertOk();

        $this->assertSame(1, Artisan::call('platform:admin:create', ['email' => 'ops@platform.test']), 'an existing administrator is not overwritten');
        $this->assertSame(1, Artisan::call('platform:admin:create', ['email' => 'not-an-email']));
    }

    public function test_sign_in_needs_the_password_then_a_totp_code_enrolled_at_first_login(): void
    {
        $user = $this->admin();

        $this->console('GET', '/auth/me')->assertUnauthorized();
        $this->console('POST', '/auth/login', ['email' => self::EMAIL, 'password' => 'wrong'])->assertUnauthorized()->assertJsonPath('error', 'invalid_credentials');
        $this->console('POST', '/auth/login', ['email' => 'nobody@platform.test', 'password' => self::PASSWORD])->assertUnauthorized()->assertJsonPath('error', 'invalid_credentials');

        $login = $this->console('POST', '/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertOk();
        $challenge = (string) $login->json('data.challenge');
        $this->assertStringStartsWith('otpauth://totp/', (string) $login->json('data.enrollment.uri'));
        $this->assertNull($login->getCookie(AuthenticatePlatform::cookieName(), false), 'the password alone opens no session');

        // The challenge is not a session, and a wrong code opens nothing.
        $this->console('GET', '/projects', cookie: $challenge)->assertUnauthorized();
        $this->console('POST', '/auth/totp', ['challenge' => $challenge, 'code' => '000000'])->assertUnauthorized()->assertJsonPath('error', 'invalid_code');

        $response = $this->console('POST', '/auth/totp', ['challenge' => $challenge, 'code' => $this->code($user)])->assertOk();
        $cookie = $response->getCookie(AuthenticatePlatform::cookieName(), false);

        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame('strict', $cookie->getSameSite());
        $this->assertNull($cookie->getDomain(), 'host-only: the cookie never reaches the host of a project');
        $this->assertSame('/platform/v1', $cookie->getPath());
        $this->assertNotNull($user->refresh()->totp_confirmed_at);
        $this->assertSame(0, PlatformSession::query()->where('hash', $cookie->getValue())->count(), 'only the hash of the token is stored');

        $this->console('GET', '/auth/me', cookie: (string) $cookie->getValue())->assertOk()->assertJsonPath('data.user.email', self::EMAIL);
        $this->console('GET', '/projects', cookie: (string) $cookie->getValue())->assertOk();

        // The challenge is spent, and the code just used is never accepted again.
        $this->console('POST', '/auth/totp', ['challenge' => $challenge, 'code' => $this->code($user)])->assertUnauthorized();
        $again = $this->console('POST', '/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertOk();
        $this->assertNull($again->json('data.enrollment'), 'the authenticator is enrolled once');
        $this->console('POST', '/auth/totp', ['challenge' => $again->json('data.challenge'), 'code' => $this->code($user)])
            ->assertUnauthorized()->assertJsonPath('error', 'invalid_code');
        $this->console('POST', '/auth/totp', ['challenge' => $again->json('data.challenge'), 'code' => $this->code($user, 30)])->assertOk();
    }

    public function test_an_account_is_locked_after_too_many_failures(): void
    {
        config(['projects.console.max_attempts' => 3, 'projects.console.login_rate_limit' => 100]);
        $user = $this->admin();

        foreach (range(1, 3) as $attempt) {
            $this->console('POST', '/auth/login', ['email' => self::EMAIL, 'password' => 'wrong'])->assertUnauthorized();
            // Counted although the request was refused; the third one locks and starts again.
            $this->assertSame($attempt % 3, $user->refresh()->failed_attempts);
        }

        // A locked account never says so: that would confirm the password.
        $this->assertTrue($user->refresh()->isLocked());
        $this->console('POST', '/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertUnauthorized()->assertJsonPath('error', 'invalid_credentials');
        $this->assertSame(0, PlatformSession::query()->count());

        $this->travel(16)->minutes();
        $login = $this->console('POST', '/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertOk();

        // Wrong codes count too.
        foreach (range(1, 3) as $ignored) {
            $this->console('POST', '/auth/totp', ['challenge' => $login->json('data.challenge'), 'code' => '000000']);
        }

        $this->assertTrue($user->refresh()->isLocked());
        $this->console('POST', '/auth/totp', ['challenge' => $login->json('data.challenge'), 'code' => $this->code($user)])->assertUnauthorized();
    }

    public function test_sign_in_attempts_are_limited_per_address(): void
    {
        config(['projects.console.login_rate_limit' => 2]);

        $this->console('POST', '/auth/login', ['email' => 'a@platform.test', 'password' => 'x'])->assertUnauthorized();
        $this->console('POST', '/auth/login', ['email' => 'b@platform.test', 'password' => 'x'])->assertUnauthorized();
        $this->console('POST', '/auth/login', ['email' => 'c@platform.test', 'password' => 'x'])->assertStatus(429);
    }

    public function test_a_session_changes_nothing_without_its_csrf_token_or_from_another_origin(): void
    {
        $project = $this->registerProject('a', 'a.projects.test');
        [$cookie, $csrf] = $this->signIn($this->admin());

        $this->console('POST', "/projects/{$project->ref}/suspend", ['reason' => 'x'], $cookie)->assertForbidden()->assertJsonPath('error', 'csrf_mismatch');
        $this->console('POST', "/projects/{$project->ref}/suspend", ['reason' => 'x'], $cookie, ['X-Console-Csrf' => 'wrong'])->assertForbidden();
        $this->console('POST', "/projects/{$project->ref}/suspend", ['reason' => 'x'], $cookie, ['X-Console-Csrf' => $csrf, 'Origin' => 'https://evil.test'])
            ->assertForbidden()->assertJsonPath('error', 'origin_refused');
        $this->assertSame('active', $project->refresh()->status);

        $this->console('POST', "/projects/{$project->ref}/suspend", ['reason' => 'x'], $cookie, ['X-Console-Csrf' => $csrf, 'Origin' => 'http://'.self::CONSOLE])->assertOk();
        $this->assertSame('suspended', $project->refresh()->status);

        $user = PlatformUser::query()->firstOrFail();
        $this->assertSame('platform_user:'.$user->id, ProjectOperation::query()->where('type', 'suspend')->latest('id')->value('requested_by'));

        // An Authorization header makes it a key request: the cookie is not looked at.
        $this->console('GET', '/projects', cookie: $cookie, headers: ['Authorization' => 'Bearer nothing'])->assertUnauthorized();

        $this->console('POST', '/auth/logout', cookie: $cookie, headers: ['X-Console-Csrf' => $csrf])->assertOk();
        $this->console('GET', '/projects', cookie: $cookie)->assertUnauthorized();
    }

    public function test_sensitive_actions_need_a_recent_authentication(): void
    {
        $project = $this->registerProject('a', 'a.projects.test');
        $user = $this->admin();
        [$cookie, $csrf] = $this->signIn($user);
        $headers = ['X-Console-Csrf' => $csrf];

        // Just signed in: recent.
        $this->console('POST', "/projects/{$project->ref}/keys", ['name' => 'web', 'kind' => 'publishable'], $cookie, $headers)->assertCreated();

        $this->travel(11)->minutes();
        $this->console('GET', '/projects', cookie: $cookie)->assertOk();
        $this->console('POST', "/projects/{$project->ref}/keys", ['name' => 'web', 'kind' => 'publishable'], $cookie, $headers)
            ->assertForbidden()->assertJsonPath('error', 'reauthentication_required');
        $this->console('PUT', "/projects/{$project->ref}/limits", ['limits' => ['max_users' => 1]], $cookie, $headers)->assertForbidden();
        $this->console('DELETE', "/projects/{$project->ref}", [], $cookie, $headers)->assertForbidden();

        $this->console('POST', '/auth/reauth', ['password' => 'wrong', 'code' => $this->code($user)], $cookie, $headers)->assertUnauthorized();
        $this->console('POST', '/auth/reauth', ['password' => self::PASSWORD, 'code' => $this->code($user)], $cookie, $headers)->assertOk();
        $this->console('POST', "/projects/{$project->ref}/keys", ['name' => 'web', 'kind' => 'secret'], $cookie, $headers)->assertCreated();
    }

    public function test_a_session_ends_when_idle_or_expired(): void
    {
        config(['projects.console.idle_minutes' => 30, 'projects.console.session_minutes' => 120]);
        [$cookie] = $this->signIn($this->admin());

        $this->travel(20)->minutes();
        $this->console('GET', '/projects', cookie: $cookie)->assertOk();
        $this->travel(31)->minutes();
        $this->console('GET', '/projects', cookie: $cookie)->assertUnauthorized();

        $this->travel(1)->minutes();
        [$cookie] = $this->signIn(PlatformUser::query()->firstOrFail());

        foreach (range(1, 5) as $ignored) {
            $this->travel(25)->minutes();
            $response = $this->console('GET', '/auth/me', cookie: $cookie);
        }

        $response->assertUnauthorized();
    }

    public function test_an_administrator_of_a_project_never_reaches_the_platform(): void
    {
        $this->registerProject('a', 'a.projects.test');
        $this->admin();

        // The strongest account a project has: its administrator, with the same e-mail and password.
        $projectAdmin = User::factory()->create(['email' => self::EMAIL, 'password' => self::PASSWORD]);
        DB::table('roles')->where('name', 'admin')->exists() ? $projectAdmin->assignRole('admin') : null;

        // Its browser session and its Sanctum token, on the console host.
        Sanctum::actingAs($projectAdmin, ['*']);
        $this->actingAs($projectAdmin);
        $this->console('GET', '/projects')->assertUnauthorized();
        $this->console('GET', '/auth/me')->assertUnauthorized();
        $this->console('GET', '/project', headers: ['X-Project-Ref' => str_repeat('a', 20)])->assertUnauthorized();
        $this->console('GET', '/projects', headers: ['Authorization' => 'Bearer '.$projectAdmin->createToken('t')->plainTextToken])->assertUnauthorized();

        // The console API does not exist on the host of its project, even with a console cookie.
        [$cookie, $csrf] = $this->signIn(PlatformUser::query()->firstOrFail());
        $this->console('GET', '/projects', cookie: $cookie, host: 'a.projects.test')->assertNotFound();
        $this->console('POST', '/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD], host: 'a.projects.test')->assertNotFound();
        $this->console('GET', '/auth/me', cookie: $cookie, host: 'a.projects.test')->assertNotFound();

        // And the administrators of the platform are no users of a project.
        $this->assertSame(0, User::query()->where('id', '!=', $projectAdmin->id)->where('email', self::EMAIL)->count());
        $this->assertNotSame('', $csrf);
    }

    public function test_the_project_header_is_honoured_for_a_signed_in_administrator_on_the_console_only(): void
    {
        $project = $this->registerProject('a', 'a.projects.test');
        $this->registerProject('b', 'b.projects.test');
        [$cookie] = $this->signIn($this->admin());
        $header = ['X-Project-Ref' => $project->ref];

        $this->console('GET', '/project', cookie: $cookie, headers: $header)
            ->assertOk()
            ->assertJsonPath('data.ref', $project->ref)
            ->assertJsonPath('data.live.users', User::query()->count());

        $this->console('GET', '/project', cookie: $cookie, headers: ['X-Project-Ref' => str_repeat('z', 20)])->assertNotFound();
        $this->console('GET', '/project', cookie: $cookie)->assertStatus(400);

        // A key is not an administrator; no authentication is a 401; a project host refuses the header.
        $this->console('GET', '/project', headers: $header + ['Authorization' => 'Bearer '.$this->key])->assertForbidden()->assertJsonPath('error', 'project_header_refused');
        $this->console('GET', '/project', headers: $header)->assertUnauthorized();
        $this->console('GET', '/projects', cookie: $cookie, headers: $header, host: 'b.projects.test')->assertForbidden();
        $this->atHost('b.projects.test')->withHeaders($header)->getJson('/api/ping')->assertForbidden()->assertJsonPath('code', 'project_header_refused');
    }

    public function test_nothing_of_the_console_exists_in_single_mode(): void
    {
        config(['projects.mode' => 'single']);

        $this->console('POST', '/auth/login', ['email' => self::EMAIL, 'password' => self::PASSWORD])->assertNotFound();
        $this->console('GET', '/auth/me')->assertNotFound();
    }

    public function test_a_lock_put_by_failed_sign_ins_does_not_stop_an_open_session_from_re_authenticating(): void
    {
        config(['projects.console.max_attempts' => 3, 'projects.console.login_rate_limit' => 100]);
        $user = $this->admin();
        [$cookie, $csrf] = $this->signIn($user);
        $headers = ['X-Console-Csrf' => $csrf];

        // Anybody locks the account from outside.
        foreach (range(1, 3) as $ignored) {
            $this->console('POST', '/auth/login', ['email' => self::EMAIL, 'password' => 'wrong'])->assertUnauthorized();
        }

        $this->assertTrue($user->refresh()->isLocked());
        $this->travel(11)->minutes();
        $this->assertTrue($user->refresh()->isLocked());

        // The administrator who is signed in still confirms who he is.
        $this->console('POST', '/auth/reauth', ['password' => 'wrong', 'code' => $this->code($user)], $cookie, $headers)->assertUnauthorized();
        $session = PlatformSession::query()->where('state', PlatformSession::ACTIVE)->firstOrFail();
        $this->assertSame(1, $session->failed_attempts, 'counted on the session');
        $this->assertSame(0, $user->refresh()->failed_attempts, 'not on the account');

        $this->console('POST', '/auth/reauth', ['password' => self::PASSWORD, 'code' => $this->code($user)], $cookie, $headers)
            ->assertOk()->assertJsonPath('data.recently_authenticated', true);
        $this->assertSame(0, $session->refresh()->failed_attempts);
    }

    public function test_a_session_that_fails_to_re_authenticate_too_often_ends_without_locking_the_account(): void
    {
        config(['projects.console.max_attempts' => 3]);
        $user = $this->admin();
        [$cookie, $csrf] = $this->signIn($user);
        $headers = ['X-Console-Csrf' => $csrf];

        foreach (range(1, 3) as $ignored) {
            $this->console('POST', '/auth/reauth', ['password' => 'wrong', 'code' => '000000'], $cookie, $headers)->assertUnauthorized();
        }

        $this->console('GET', '/projects', cookie: $cookie)->assertUnauthorized();
        $this->assertSame(0, PlatformSession::query()->count());
        $this->assertFalse($user->refresh()->isLocked());
        $this->assertSame(0, $user->failed_attempts);

        $this->travel(30)->seconds();
        $this->signIn($user);
    }

    public function test_every_refused_sign_in_costs_one_hash_check_and_no_hashing(): void
    {
        config(['projects.console.max_attempts' => 2, 'projects.console.login_rate_limit' => 100]);
        $user = $this->admin();

        $hasher = new class($this->app->make(Hasher::class)) implements Hasher
        {
            public int $made = 0;

            public int $checked = 0;

            public function __construct(private readonly Hasher $inner) {}

            public function info($hashedValue)
            {
                return $this->inner->info($hashedValue);
            }

            public function make($value, array $options = [])
            {
                $this->made++;

                return $this->inner->make($value, $options);
            }

            public function check($value, $hashedValue, array $options = [])
            {
                $this->checked++;

                return $this->inner->check($value, $hashedValue, $options);
            }

            public function needsRehash($hashedValue, array $options = [])
            {
                return $this->inner->needsRehash($hashedValue, $options);
            }
        };

        $attempt = function (string $email, string $password) use ($hasher): array {
            // A new instance each time, as each request of php-fpm gets one.
            $auth = new PlatformAuth($this->app->make('config'), $hasher, $this->app->make('cache.store'));
            [$made, $checked] = [$hasher->made, $hasher->checked];

            try {
                $auth->attempt($email, $password, null, null);
                $this->fail('The sign-in was accepted.');
            } catch (PlatformAuthFailure $e) {
                $this->assertSame('invalid_credentials', $e->reason);
            }

            return [$hasher->made - $made, $hasher->checked - $checked];
        };

        // The dummy hash is made once for the installation, then kept.
        $attempt('nobody@platform.test', 'x');

        $this->assertSame([0, 1], $attempt('nobody@platform.test', 'x'), 'unknown e-mail');
        $this->assertSame([0, 1], $attempt(self::EMAIL, 'wrong'), 'wrong password');
        $this->assertSame([0, 1], $attempt(self::EMAIL, 'wrong'), 'wrong password, the account locks');
        $this->assertTrue($user->refresh()->isLocked());
        $this->assertSame([0, 1], $attempt(self::EMAIL, self::PASSWORD), 'locked account');

        $user->forceFill(['locked_until' => null, 'disabled_at' => now()])->save();
        $this->assertSame([0, 1], $attempt(self::EMAIL, self::PASSWORD), 'disabled account');
    }

    public function test_signing_in_needs_a_json_body_from_the_console_itself(): void
    {
        $user = $this->admin();
        $uri = '/platform/v1/auth/login';
        $fields = ['email' => self::EMAIL, 'password' => self::PASSWORD];

        // What a form of another site can send: url-encoded, or JSON text as text/plain.
        $this->flushHeaders();
        $this->atHost(self::CONSOLE)->post($uri, $fields)->assertStatus(415)->assertJsonPath('error', 'json_required');
        $this->atHost(self::CONSOLE)->call('POST', $uri, [], [], [], ['CONTENT_TYPE' => 'text/plain'], (string) json_encode($fields))
            ->assertStatus(415)->assertJsonPath('error', 'json_required');
        $this->atHost(self::CONSOLE)->call('POST', '/platform/v1/auth/totp', [], [], [], ['CONTENT_TYPE' => 'text/plain'], (string) json_encode(['challenge' => str_repeat('a', 48), 'code' => '000000']))
            ->assertStatus(415);
        $this->assertSame(0, PlatformSession::query()->count(), 'no challenge was issued');

        // JSON from a page of another origin.
        $this->console('POST', '/auth/login', $fields, headers: ['Origin' => 'https://evil.test'])->assertForbidden()->assertJsonPath('error', 'origin_refused');
        $this->console('POST', '/auth/totp', ['challenge' => str_repeat('a', 48), 'code' => '000000'], headers: ['Origin' => 'https://evil.test'])->assertForbidden();
        $this->assertSame(0, PlatformSession::query()->count());

        $login = $this->console('POST', '/auth/login', $fields, headers: ['Origin' => 'http://'.self::CONSOLE])->assertOk();
        $this->console('POST', '/auth/totp', ['challenge' => $login->json('data.challenge'), 'code' => $this->code($user)], headers: ['Origin' => 'http://'.self::CONSOLE])->assertOk();
    }
}
