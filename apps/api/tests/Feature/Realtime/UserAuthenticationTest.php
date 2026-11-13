<?php

declare(strict_types=1);

namespace Tests\Feature\Realtime;

use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;

/**
 * Pusher user authentication (/api/broadcasting/user-auth, Broadcast::userRoutes):
 * the socket is bound to the account id so that blocking the account can
 * terminate its connections. Same gates as /api/broadcasting/auth.
 * https://pusher.com/docs/channels/using_channels/user-authentication/
 */
class UserAuthenticationTest extends RealtimeTestCase
{
    private const ENDPOINT = '/api/broadcasting/user-auth';

    private const SOCKET_ID = '1234.5678';

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../../bootstrap/app.php';

        $app->booting(function () use ($app): void {
            $app['config']->set([
                'broadcasting.default' => 'pusher',
                'broadcasting.connections.pusher.key' => 'test-key',
                'broadcasting.connections.pusher.secret' => 'test-secret',
                'broadcasting.connections.pusher.app_id' => 'test-app',
                'broadcasting.connections.pusher.client_options.handler' => self::offlinePusher(),
            ]);
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    public function test_a_verified_user_gets_a_signature_bound_to_their_id(): void
    {
        $user = $this->makeUser();
        Sanctum::actingAs($user);

        $response = $this->signIn()->assertOk();
        $body = $response->json();

        $this->assertIsArray($body);
        $this->assertArrayHasKey('auth', $body);
        $this->assertArrayHasKey('user_data', $body);
        $this->assertSame(['id' => (string) $user->id], json_decode((string) $body['user_data'], true));

        // pusher-php-server signature: key:HMAC-SHA256("{socket}::user::{user_data}", secret).
        $expected = 'test-key:'.hash_hmac('sha256', self::SOCKET_ID.'::user::'.$body['user_data'], 'test-secret');
        $this->assertSame($expected, $body['auth']);
    }

    public function test_a_guest_is_refused(): void
    {
        $this->signIn()->assertUnauthorized();
    }

    public function test_an_unverified_or_blocked_account_is_refused(): void
    {
        Sanctum::actingAs($this->makeUser(verified: false));
        $this->signIn()->assertForbidden();

        $blocked = $this->makeUser();
        $blocked->forceFill(['is_blocked' => true])->save();
        Sanctum::actingAs($blocked);
        $this->signIn()->assertForbidden();
    }

    public function test_a_pending_second_factor_is_refused(): void
    {
        // OTP enabled, code not validated yet for this token / session
        // (App\Services\SecondFactorSession): the socket is not signed in.
        $user = $this->makeUser();
        $user->forceFill(['otp_enabled' => true, 'otp_status_auth' => false])->save();
        Sanctum::actingAs($user);

        $this->signIn()->assertForbidden()->assertJsonPath('otp_required', true);
    }

    public function test_the_endpoint_carries_the_gates_of_the_channel_authorization(): void
    {
        $routes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_ends_with($route->uri(), 'broadcasting/user-auth'));

        $this->assertSame(['api/broadcasting/user-auth'], $routes->map->uri()->unique()->values()->all());
        foreach ($routes as $route) {
            $middleware = $route->gatherMiddleware();
            $this->assertContains('auth:sanctum', $middleware);
            $this->assertContains('user.is.blocked', $middleware);
            $this->assertContains('otp.verified', $middleware);
        }
    }

    private function signIn(): TestResponse
    {
        return $this->postJson(self::ENDPOINT, ['socket_id' => self::SOCKET_ID]);
    }
}
