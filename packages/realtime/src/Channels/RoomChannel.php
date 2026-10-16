<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Channels;

use Illuminate\Contracts\Auth\Authenticatable;
use SupabaseLaravel\Realtime\Contracts\RoomAuthorizer;

/**
 * presence-realtime.room.{room}: presence and client-to-client broadcast,
 * admitted by the configured RoomAuthorizer which also returns the member
 * information shared with the room.
 */
class RoomChannel
{
    public function __construct(protected RoomAuthorizer $authorizer) {}

    /**
     * @return array<string, mixed>|false
     */
    public function join(Authenticatable $user, string $room): array|false
    {
        return $this->authorizer->join($user, $room);
    }
}
