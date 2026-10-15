<?php

namespace Tests\Feature;

use App\Models\User;
use BenBjurstrom\Otpz\Enums\OtpStatus;
use BenBjurstrom\Otpz\Models\Otp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The OTP second factor is bound to the credential that carries the request
 * (the SPA session, or a Sanctum token), not to the user row: validating the
 * code on one browser never opens another session that only knows the
 * password.
 *
 * Each "device" below only carries its own session cookie (or Bearer token)
 * and is sent from the SPA origin, like the browser; the in-memory guards and
 * session are reset before every request so nothing leaks between devices.
 */
class SecondFactorEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'P@sser13-Test';

    private const SPA_ORIGIN = 'http://localhost:4200';

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function test_protected_endpoints_refuse_an_otp_enabled_session_before_the_code(): void
    {
        $user = $this->makeUser('user', true);
        $device = $this->login($user);

        foreach ([
            ['GET', '/api/user-menus'],
            ['GET', '/api/notifications'],
            ['GET', '/api/documents'],
            ['GET', '/api/modules-manifest'],
            ['POST', '/api/broadcasting/auth'],
            ['POST', '/api/toggle-otp'],
        ] as [$method, $uri]) {
            $this->send($device, $method, $uri)
                ->assertStatus(403)
                ->assertJsonPath('otp_required', true);
        }

        $this->assertTrue((bool) $user->fresh()->otp_enabled, 'disabling the second factor needs the second factor');
    }

    public function test_authenticate_reports_the_pending_code_without_the_profile(): void
    {
        $user = $this->makeUser('user', true);
        $device = $this->login($user);

        $json = $this->send($device, 'GET', '/api/authenticate')
            ->assertOk()
            ->assertJsonPath('status', true)
            ->assertJsonPath('otp_required', true)
            ->assertJsonPath('otp_pending', true)
            ->assertJsonPath('status_otp', false)
            ->assertJsonPath('menu', null)
            ->assertJsonPath('user.roles.0.name', 'user')
            ->json();

        $this->assertSame($this->activeOtp($user)->id, $json['otp_id']);
        $this->assertArrayNotHasKey('email', $json['user']);
        $this->assertArrayNotHasKey('permissions', $json['user']);
    }

    public function test_verifying_the_code_opens_the_session(): void
    {
        $user = $this->makeUser('user', true);
        $device = $this->login($user);

        $this->verify($device, $user)->assertOk()->assertJsonPath('success', true);

        $this->send($device, 'GET', '/api/user-menus')->assertOk();
        $this->send($device, 'GET', '/api/authenticate')
            ->assertOk()
            ->assertJsonPath('otp_pending', false)
            ->assertJsonPath('status_otp', true)
            ->assertJsonPath('user.email', $user->email);
    }

    public function test_the_code_of_one_session_does_not_open_another_one(): void
    {
        $user = $this->makeUser('user', true);

        $first = $this->login($user);
        $this->verify($first, $user)->assertOk();

        // Another browser logs in with the password only.
        $this->travel(2)->minutes();
        $second = $this->login($user);

        $this->send($second, 'GET', '/api/user-menus')->assertStatus(403)->assertJsonPath('otp_required', true);
        $this->send($second, 'GET', '/api/authenticate')->assertJsonPath('otp_pending', true);

        // The first device stays open; the second one needs its own code.
        $this->send($first, 'GET', '/api/user-menus')->assertOk();
        $this->verify($second, $user)->assertOk();
        $this->send($second, 'GET', '/api/user-menus')->assertOk();
    }

    public function test_a_new_login_on_the_same_browser_needs_the_code_again(): void
    {
        $user = $this->makeUser('user', true);
        $device = $this->login($user);
        $this->verify($device, $user)->assertOk();

        $this->travel(2)->minutes();
        $device = $this->login($user, $device);

        $this->send($device, 'GET', '/api/user-menus')->assertStatus(403)->assertJsonPath('otp_required', true);
    }

    public function test_a_login_right_after_another_one_is_not_refused(): void
    {
        $user = $this->makeUser('user', true);
        $first = $this->login($user);

        // Second login within the one-code-per-minute window: the code already
        // e-mailed stays the one to type.
        $second = $this->login($user);

        $this->assertTrue($second['otp_required']);
        $this->assertSame($this->activeOtp($user)->id, $second['otp_id']);
        $this->verify($second, $user)->assertOk();
        $this->send($second, 'GET', '/api/user-menus')->assertOk();
        $this->send($first, 'GET', '/api/user-menus')->assertStatus(403);
    }

    public function test_an_account_without_otp_is_not_affected(): void
    {
        $user = $this->makeUser('user', false);
        $device = $this->login($user);

        $this->assertFalse($device['otp_required']);
        $this->send($device, 'GET', '/api/user-menus')->assertOk();
        $this->send($device, 'GET', '/api/authenticate')
            ->assertJsonPath('otp_required', false)
            ->assertJsonPath('otp_pending', false)
            ->assertJsonPath('user.email', $user->email);
    }

    public function test_an_admin_with_otp_gets_the_same_treatment(): void
    {
        $admin = $this->makeUser('admin', true);
        $device = $this->login($admin);

        $this->assertTrue($device['otp_required']);
        $this->send($device, 'GET', '/api/users/stats')->assertStatus(403)->assertJsonPath('otp_required', true);

        $this->verify($device, $admin)->assertOk();
        $this->send($device, 'GET', '/api/users/stats')->assertOk();
    }

    public function test_enabling_otp_from_an_open_session_keeps_it_open_and_challenges_the_others(): void
    {
        $user = $this->makeUser('user', false);
        $device = $this->login($user);
        $otherDevice = $this->login($user);

        $this->send($device, 'POST', '/api/toggle-otp', ['otp_enabled' => true])->assertOk();

        $this->send($device, 'GET', '/api/user-menus')->assertOk();
        $this->send($otherDevice, 'GET', '/api/user-menus')->assertStatus(403)->assertJsonPath('otp_required', true);
    }

    public function test_a_bearer_token_needs_its_own_code(): void
    {
        $user = $this->makeUser('user', true);
        $token = ['session' => null, 'token' => $user->createToken('api-client')->plainTextToken, 'stateless' => true];

        $this->send($token, 'GET', '/api/user-menus')->assertStatus(403)->assertJsonPath('otp_required', true);

        $otpId = $this->send($token, 'POST', '/api/send-otp')->assertOk()->json('otp_id');
        $this->forceCode(Otp::findOrFail($otpId));
        $this->send($token, 'POST', '/api/verify-otp', ['otp_id' => $otpId, 'code' => '12345'])->assertOk();

        $this->send($token, 'GET', '/api/user-menus')->assertOk();

        // Another token of the same account is still closed.
        $other = ['session' => null, 'token' => $user->createToken('other-client')->plainTextToken, 'stateless' => true];
        $this->send($other, 'GET', '/api/user-menus')->assertStatus(403);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function makeUser(string $role, bool $otp): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'password' => Hash::make(self::PASSWORD),
            'session_normal' => 120,
            'session_expiration' => 420,
        ]);
        $user->forceFill(['otp_enabled' => $otp])->save();
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    /**
     * Logs in from a browser (a fresh one unless $device is given).
     *
     * @return array{session: ?string, otp_required: bool, otp_id: ?string}
     */
    private function login(User $user, ?array $device = null): array
    {
        $device ??= ['session' => null];
        $uri = $user->hasRole('admin') ? '/api/admin/login' : '/api/login';

        $response = $this->send($device, 'POST', $uri, [
            'email' => $user->email,
            'password' => self::PASSWORD,
        ])->assertOk();

        $device['otp_required'] = (bool) $response->json('otp_required');
        $device['otp_id'] = $response->json('otp_id');

        return $device;
    }

    /** Verifies the code of the user's active OTP from this device. */
    private function verify(array &$device, User $user): TestResponse
    {
        $otp = $this->activeOtp($user);
        $this->forceCode($otp);

        return $this->send($device, 'POST', '/api/verify-otp', ['otp_id' => $otp->id, 'code' => '12345']);
    }

    private function activeOtp(User $user): Otp
    {
        return $user->otps()->where('status', OtpStatus::ACTIVE)->latest('created_at')->firstOrFail();
    }

    /** The e-mailed code is random: give the active code a known value. */
    private function forceCode(Otp $otp): void
    {
        $otp->forceFill(['code' => Hash::make('12345')])->save();
    }

    /**
     * One request from a device: only its own session cookie (sent from the
     * SPA origin, so Sanctum runs the stateful pipeline) or Bearer token.
     */
    private function send(array &$device, string $method, string $uri, array $data = []): TestResponse
    {
        // Fresh "process" per request: no guard or session attributes left
        // over by the previous one.
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('api');
        $this->app['session']->driver()->flush();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];

        $headers = ['Accept-Language' => 'fr'];

        if (! empty($device['token'])) {
            $headers['Authorization'] = 'Bearer '.$device['token'];
        } else {
            $headers['Origin'] = self::SPA_ORIGIN;
            $headers['Referer'] = self::SPA_ORIGIN.'/';
            if (! empty($device['session'])) {
                // JSON test requests only carry cookies "with credentials".
                $this->withCredentials()->withCookie(config('session.cookie'), $device['session']);
            }
        }

        $response = $this->json($method, $uri, $data, $headers);

        // A browser keeps the session cookie it is given; a token client has
        // no cookie jar.
        $sessionCookie = $response->getCookie(config('session.cookie'));
        if ($sessionCookie !== null && empty($device['stateless'])) {
            $device['session'] = $sessionCookie->getValue();
        }

        return $response;
    }
}
