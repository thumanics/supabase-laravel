<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Broadcasting;

use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Contracts\Config\Repository;
use RuntimeException;
use SupabaseLaravel\Realtime\Contracts\ConnectionTerminator;

/**
 * POST /apps/{app_id}/users/{user_id}/terminate_connections on the Pusher
 * HTTP API (Soketi implements it), through the Pusher client of the
 * `pusher` broadcaster (pusher-php-server, already configured by
 * config/broadcasting.php). The user id is the one the application returned
 * at /broadcasting/user-auth.
 */
class PusherConnectionTerminator implements ConnectionTerminator
{
    public function __construct(
        protected BroadcastManager $broadcast,
        protected Repository $config,
    ) {}

    public function terminate(int|string $userId): void
    {
        $connection = (string) $this->config->get('realtime.terminate.connection', 'pusher');
        $broadcaster = $this->broadcast->connection($connection);

        if (! $broadcaster instanceof PusherBroadcaster) {
            throw new RuntimeException("Broadcast connection [{$connection}] is not a Pusher one: cannot terminate the connections of user [{$userId}].");
        }

        $broadcaster->getPusher()->terminateUserConnections((string) $userId);
    }
}
