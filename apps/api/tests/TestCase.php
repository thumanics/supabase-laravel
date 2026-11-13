<?php

namespace Tests;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use CreatesApplication;

    /**
     * No test reaches a realtime server: a test that selects the `pusher`
     * broadcaster (to check a signature, a private channel) used to call the
     * host of .env, which answers on a developer machine and not on CI. The
     * HTTP client of the broadcaster now answers 200 by itself.
     */
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'broadcasting.connections.pusher.client_options.handler' => self::offlinePusher(),
            // A test blocks an account and drains at once: no memory of the
            // subscribers between two changes (production keeps them 2 s).
            'realtime.subscriber_cache_ms' => 0,
        ]);
    }

    /**
     * Guzzle handler answering 200 without any network. A test that selects
     * the pusher broadcaster while the application boots (the broadcaster is
     * built when routes/channels.php loads) sets it in that same config.
     */
    public static function offlinePusher(): callable
    {
        return static fn () => Create::promiseFor(new Response(200, [], '{}'));
    }
}
