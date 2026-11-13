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

        config(['broadcasting.connections.pusher.client_options.handler' => static fn () => Create::promiseFor(new Response(200, [], '{}'))]);
    }
}
