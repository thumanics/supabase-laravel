<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The server-to-Soketi channel verifies TLS certificates unless
 * explicitly disabled through PUSHER_VERIFY_TLS.
 */
class BroadcastTlsConfigTest extends TestCase
{
    public function test_pusher_client_verifies_tls_by_default(): void
    {
        $connection = config('broadcasting.connections.pusher');

        $this->assertTrue($connection['client_options']['verify'] ?? null);
        $this->assertArrayNotHasKey('curl_options', $connection['options']);
        $this->assertArrayNotHasKey('verify_peer', $connection['options']);
    }
}
