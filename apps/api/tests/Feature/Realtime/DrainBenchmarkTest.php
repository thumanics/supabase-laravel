<?php

declare(strict_types=1);

namespace Tests\Feature\Realtime;

use App\Models\Chat\Channel;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use SupabaseLaravel\Realtime\Facades\Realtime;
use SupabaseLaravel\Realtime\Subscriptions\SubscriptionStore;
use Tests\Feature\Chat\ChatTestCase;

/**
 * Load measure of the realtime path, not a test of behaviour: how many
 * changes per second the listener drains from the outbox when each change
 * is re-read under the row policies of N subscribers and signed for the
 * Pusher protocol (the HTTP call itself is answered locally).
 *
 *   REALTIME_BENCH=1 php artisan test --filter=DrainBenchmarkTest
 *   REALTIME_BENCH=1 REALTIME_BENCH_PHOENIX=1 php artisan test --filter=DrainBenchmarkTest
 *
 * Skipped otherwise, so the suite stays fast. The volumes stay small: the
 * whole measure runs inside the transaction of the test, whose lock table
 * fills up beyond a few thousand deliveries.
 */
class DrainBenchmarkTest extends ChatTestCase
{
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

            // REALTIME_BENCH_PHOENIX=1: the messages go to the room of their
            // channel on the Phoenix server (answered locally here) instead of
            // member by member.
            if (env('REALTIME_BENCH_PHOENIX')) {
                $app['config']->set([
                    'chat.phoenix.enabled' => true,
                    'chat.phoenix.url' => 'http://phoenix.test:4000',
                    'chat.phoenix.ws_url' => 'ws://realtime-dev.test:4000/socket',
                    'chat.phoenix.jwt_secret' => 'a-shared-secret-of-at-least-32-characters',
                ]);
            }
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    public function test_drain_throughput_by_number_of_subscribers(): void
    {
        if (! env('REALTIME_BENCH')) {
            $this->markTestSkipped('Set REALTIME_BENCH=1 to run the realtime load measure.');
        }

        config(['realtime.subscriber_cache_ms' => 2000]);
        Http::fake(['phoenix.test*' => Http::response(['ok' => true], 202)]);

        foreach ([[10, 200], [50, 200], [200, 200]] as [$subscribers, $messages]) {
            $owner = $this->makeUser();
            $channel = $this->makeChannel($owner, Channel::TYPE_PUBLIC);
            $store = app(SubscriptionStore::class);
            $store->record($owner->id, 'chat_messages', "1.{$owner->id}");

            for ($index = 1; $index < $subscribers; $index++) {
                $member = $this->makeUser();
                $this->addMember($channel, $member);
                $store->record($member->id, 'chat_messages', "1.{$member->id}");
            }

            Realtime::drain();

            for ($index = 0; $index < $messages; $index++) {
                $this->say($channel, $owner, "message {$index}");
            }

            $started = microtime(true);
            $drained = Realtime::drain();
            $seconds = microtime(true) - $started;

            fwrite(STDERR, PHP_EOL.sprintf(
                'REALTIME DRAIN %4d subscribers: %4d changes in %6.2f s = %6.0f changes/s, %7.0f deliveries/s, %5.1f ms per change',
                $subscribers, $drained, $seconds, $drained / $seconds, $drained * $subscribers / $seconds, 1000 * $seconds / max(1, $drained),
            ));

            $this->assertGreaterThanOrEqual($messages, $drained);
            $this->assertSame(0, DB::table('realtime_outbox')->whereNotNull('last_error')->count(), 'no change may fail while being measured');
        }
    }
}
