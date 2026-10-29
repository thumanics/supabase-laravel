<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Broadcasting;

use SupabaseLaravel\Realtime\Contracts\ConnectionTerminator;

/**
 * No realtime server to talk to (`realtime.terminate.connection` null: tests,
 * the `log` or `null` broadcasters): blocking an account terminates nothing.
 */
class NullConnectionTerminator implements ConnectionTerminator
{
    public function terminate(int|string $userId): void {}
}
