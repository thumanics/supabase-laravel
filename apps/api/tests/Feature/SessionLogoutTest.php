<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Logging out from the SPA ends the session guard on this browser: the next
 * account logging in from the same browser is not refused, and the
 * "remember me" cookie does not log the previous user back in.
 */
class SessionLogoutTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'P@sser13-Test';

    /** @var array<string, string> cookie jar of the simulated browser */
    private array $jar = [];

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('user', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function makeUser(): User
    {
        $user = User::factory()->create(['password' => Hash::make(self::PASSWORD), 'otp_enabled' => false]);
        $user->assignRole('user');

        return $user;
    }

    private function send(string $method, string $uri, array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('api');
        $this->app['session']->driver()->flush();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];

        $this->withCredentials();
        foreach ($this->jar as $name => $value) {
            if ($name === 'auth_session_minutes') {
                $this->withUnencryptedCookie($name, $value);
            } else {
                $this->withCookie($name, $value);
            }
        }

        $response = $this->json($method, $uri, $data, [
            'Origin' => 'http://localhost:4200',
            'Referer' => 'http://localhost:4200/',
        ]);

        foreach ($response->headers->getCookies() as $cookie) {
            $name = $cookie->getName();
            if ($cookie->isCleared()) {
                unset($this->jar[$name]);

                continue;
            }
            $this->jar[$name] = $name === 'auth_session_minutes'
                ? $cookie->getValue()
                : (string) $response->getCookie($name)?->getValue();
        }

        return $response;
    }

    public function test_another_account_can_log_in_right_after_a_logout_on_the_same_browser(): void
    {
        $first = $this->makeUser();
        $second = $this->makeUser();

        $this->send('POST', '/api/login', ['email' => $first->email, 'password' => self::PASSWORD, 'remember_me' => true])->assertOk();
        $this->send('GET', '/api/user-menus')->assertOk();
        $this->send('POST', '/api/logout')->assertOk();

        // Logged out: neither the session nor the remember-me cookie open it again.
        $this->send('GET', '/api/user-menus')->assertStatus(401);
        $this->send('GET', '/api/authenticate')->assertOk()->assertJsonPath('status', false);

        $this->send('POST', '/api/login', ['email' => $second->email, 'password' => self::PASSWORD])->assertOk();
        $this->send('GET', '/api/authenticate')->assertOk()->assertJsonPath('user.email', $second->email);
        $this->send('GET', '/api/user-menus')->assertOk();
    }

    public function test_the_session_keeps_one_id_across_requests(): void
    {
        $user = $this->makeUser();
        $cookie = config('session.cookie');

        $this->send('POST', '/api/login', ['email' => $user->email, 'password' => self::PASSWORD])->assertOk();
        $afterLogin = $this->jar[$cookie];

        // StartSession runs once per SPA request (Sanctum's stateful pipeline,
        // after cookie decryption): the id is not copied under a new one on
        // every request.
        $this->send('GET', '/api/user-menus')->assertOk();
        $this->send('GET', '/api/notifications')->assertOk();

        $this->assertSame($afterLogin, $this->jar[$cookie]);
    }
}
