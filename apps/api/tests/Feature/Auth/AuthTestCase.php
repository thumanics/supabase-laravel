<?php

namespace Tests\Feature\Auth;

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
 * Shared "devices" harness for the packages/auth feature tests: a device is
 * either a browser (its own session cookie jar, requests sent from the SPA
 * origin so Sanctum runs the stateful pipeline) or a token client (Bearer
 * access token, no cookies). Guards and session are reset before every
 * request so nothing leaks between devices.
 */
abstract class AuthTestCase extends TestCase
{
    use RefreshDatabase;

    protected const PASSWORD = 'P@sser13-Test';

    protected const SPA_ORIGIN = 'http://localhost:4200';

    /** Cookies the application neither encrypts nor expects encrypted. */
    protected const PLAIN_COOKIES = ['auth_session_minutes', 'sso_state'];

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function makeUser(string $role = 'user', bool $otp = false): User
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
     * Browser login through the application's own endpoint.
     *
     * @return array{jar: array<string, string>, otp_required: bool, otp_id: ?string}
     */
    protected function browserLogin(User $user, ?array $device = null, bool $remember = false): array
    {
        $device ??= ['jar' => []];
        $uri = $user->hasRole('admin') ? '/api/admin/login' : '/api/login';

        $response = $this->send($device, 'POST', $uri, [
            'email' => $user->email,
            'password' => self::PASSWORD,
            'remember_me' => $remember,
        ])->assertOk();

        $device['otp_required'] = (bool) $response->json('otp_required');
        $device['otp_id'] = $response->json('otp_id');

        return $device;
    }

    /**
     * Token client login through POST /auth/v1/token?grant_type=password.
     *
     * @return array{token: string, refresh: string, response: array<string, mixed>}
     */
    protected function tokenLogin(User $user, string $deviceName = 'phone'): array
    {
        $response = $this->json('POST', '/auth/v1/token?grant_type=password', [
            'email' => $user->email,
            'password' => self::PASSWORD,
            'device_name' => $deviceName,
        ])->assertOk();

        return [
            'token' => $response->json('access_token'),
            'refresh' => $response->json('refresh_token'),
            'response' => $response->json(),
        ];
    }

    /** Verifies the pending e-mail OTP of the user from this browser. */
    protected function verifyEmailOtp(array &$device, User $user): TestResponse
    {
        $otp = $user->otps()->where('status', OtpStatus::ACTIVE)->latest('created_at')->firstOrFail();
        $otp->forceFill(['code' => Hash::make('12345')])->save();

        return $this->send($device, 'POST', '/api/verify-otp', ['otp_id' => $otp->id, 'code' => '12345']);
    }

    protected function forceOtpCode(string $otpId, string $code = '12345'): void
    {
        Otp::findOrFail($otpId)->forceFill(['code' => Hash::make($code)])->save();
    }

    /**
     * One request from a device: a browser carries its cookie jar (SPA
     * origin), a token client only its Bearer token.
     */
    protected function send(array &$device, string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->app['auth']->shouldUse('api');
        $this->app['session']->driver()->flush();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];

        $headers += ['Accept-Language' => 'fr'];

        if (! empty($device['token'])) {
            $headers['Authorization'] = 'Bearer '.$device['token'];
        } else {
            $headers['Origin'] = self::SPA_ORIGIN;
            $headers['Referer'] = self::SPA_ORIGIN.'/';
            $headers['User-Agent'] = $device['user_agent'] ?? 'Mozilla/5.0 (TestBrowser)';
            $this->withCredentials();
            foreach ($device['jar'] ?? [] as $name => $value) {
                if (in_array($name, self::PLAIN_COOKIES, true)) {
                    $this->withUnencryptedCookie($name, $value);
                } else {
                    $this->withCookie($name, $value);
                }
            }
        }

        $response = $this->json($method, $uri, $data, $headers);

        if (empty($device['token'])) {
            foreach ($response->headers->getCookies() as $cookie) {
                $name = $cookie->getName();
                if ($cookie->isCleared()) {
                    unset($device['jar'][$name]);

                    continue;
                }
                $device['jar'][$name] = in_array($name, self::PLAIN_COOKIES, true)
                    ? $cookie->getValue()
                    : (string) $response->getCookie($name)?->getValue();
            }
        }

        return $response;
    }

    protected function tokenDevice(string $token): array
    {
        return ['token' => $token];
    }
}
