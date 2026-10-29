<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Contracts;

/**
 * Closes every websocket connection a user signed in with (Pusher user
 * authentication, https://pusher.com/docs/channels/using_channels/user-authentication/):
 * the server-side half of a blocked account losing its realtime access.
 */
interface ConnectionTerminator
{
    /**
     * @throws \Throwable when the realtime server could not be reached or refused
     */
    public function terminate(int|string $userId): void;
}
