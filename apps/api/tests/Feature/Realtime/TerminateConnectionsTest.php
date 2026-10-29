<?php

declare(strict_types=1);

namespace Tests\Feature\Realtime;

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Psr\Http\Message\RequestInterface;
use Pusher\ApiErrorException;
use RuntimeException;
use SupabaseLaravel\Realtime\Broadcasting\NullConnectionTerminator;
use SupabaseLaravel\Realtime\Broadcasting\PusherConnectionTerminator;
use SupabaseLaravel\Realtime\Contracts\ConnectionTerminator;
use SupabaseLaravel\Realtime\RealtimeManager;
use Tests\Feature\Rest\RestTestCase;

/**
 * Blocking an account closes its websocket connections through the Pusher
 * HTTP API (`terminate_connections`, Soketi), with the id the account got at
 * /api/broadcasting/user-auth. The call is best effort: a realtime server
 * that is down is logged, the block still happens.
 */
class TerminateConnectionsTest extends RestTestCase
{
    /** @var list<array{request: RequestInterface}> */
    private array $history = [];

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Queue::fake();
    }

    public function test_the_pusher_terminator_posts_to_the_users_terminate_connections_endpoint(): void
    {
        $this->fakePusher([new Response(200, [], '{}')]);

        app(PusherConnectionTerminator::class)->terminate(42);

        $this->assertCount(1, $this->history);
        $request = $this->history[0]['request'];
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/apps/test-app/users/42/terminate_connections', $request->getUri()->getPath());
        $this->assertSame('{}', (string) $request->getBody());
        parse_str($request->getUri()->getQuery(), $query);
        $this->assertSame('test-key', $query['auth_key'] ?? null);
        $this->assertArrayHasKey('auth_signature', $query);
    }

    public function test_a_refusal_of_the_pusher_api_is_an_exception_for_the_caller(): void
    {
        $this->fakePusher([new Response(500, [], 'boom')]);

        $this->expectException(ApiErrorException::class);
        app(PusherConnectionTerminator::class)->terminate(42);
    }

    public function test_a_connection_that_is_not_pusher_is_refused(): void
    {
        config(['realtime.terminate.connection' => 'null']);
        $this->expectException(RuntimeException::class);
        app(PusherConnectionTerminator::class)->terminate(42);
    }

    public function test_the_terminator_is_null_when_no_connection_is_configured(): void
    {
        config(['realtime.terminate.connection' => null]);
        $this->assertInstanceOf(NullConnectionTerminator::class, app(ConnectionTerminator::class));
    }

    public function test_blocking_an_account_terminates_its_connections_and_unblocking_does_not(): void
    {
        $terminated = [];
        $this->bindTerminator(function (int|string $userId) use (&$terminated): void {
            $terminated[] = $userId;
        });
        $target = $this->makeUser('user', ['email_verified_at' => now(), 'otp_enabled' => false]);
        $this->actingAsUser('admin');

        $this->postJson("/api/users/{$target->slug}/block")->assertOk();
        $this->assertSame([$target->id], $terminated);

        $this->postJson("/api/users/{$target->slug}/unblock")->assertOk();
        $this->assertSame([$target->id], $terminated);
    }

    public function test_a_realtime_server_that_is_down_is_logged_and_the_block_still_happens(): void
    {
        $this->bindTerminator(function (): void {
            throw new RuntimeException('connection refused');
        });
        Log::spy();
        $target = $this->makeUser('user', ['email_verified_at' => now(), 'otp_enabled' => false]);
        $this->actingAsUser('admin');

        $this->postJson("/api/users/{$target->slug}/block")->assertOk();

        $this->assertTrue($target->fresh()?->isBlocked());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message): bool => str_contains($message, "user {$target->id}") && str_contains($message, 'connection refused'))
            ->once();
    }

    /**
     * The `pusher` broadcaster with a Guzzle mock handler instead of the
     * network (config/broadcasting.php `client_options` reaches the Guzzle
     * client pusher-php-server sends through).
     *
     * @param  list<Response>  $responses
     */
    private function fakePusher(array $responses): void
    {
        $handler = HandlerStack::create(new MockHandler($responses));
        $handler->push(Middleware::history($this->history));

        config([
            'realtime.terminate.connection' => 'pusher',
            'broadcasting.connections.pusher.key' => 'test-key',
            'broadcasting.connections.pusher.secret' => 'test-secret',
            'broadcasting.connections.pusher.app_id' => 'test-app',
            'broadcasting.connections.pusher.options.host' => 'soketi.test',
            'broadcasting.connections.pusher.options.port' => 6001,
            'broadcasting.connections.pusher.options.scheme' => 'http',
            'broadcasting.connections.pusher.options.useTLS' => false,
            'broadcasting.connections.pusher.client_options' => ['handler' => $handler],
        ]);
        app(BroadcastManager::class)->forgetDrivers();
    }

    /**
     * @param  \Closure(int|string): void  $terminate
     */
    private function bindTerminator(\Closure $terminate): void
    {
        $this->app->instance(ConnectionTerminator::class, new class($terminate) implements ConnectionTerminator
        {
            public function __construct(private readonly \Closure $terminate) {}

            public function terminate(int|string $userId): void
            {
                ($this->terminate)($userId);
            }
        });
        // The manager may already hold the previous terminator.
        $this->app->forgetInstance(RealtimeManager::class);
    }
}
