<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Events\Dispatcher;
use SupabaseLaravel\Realtime\Contracts\RoomAuthorizer;
use SupabaseLaravel\Realtime\Events\RoomMessage;

/**
 * Relays a message from a member to the other members of a room, after the
 * same rule that admits to the presence channel.
 */
class BroadcastToRoom
{
    public function __construct(
        protected RoomAuthorizer $authorizer,
        protected Dispatcher $events,
        protected Repository $config,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws AuthorizationException when the user may not join the room
     */
    public function handle(Authenticatable $user, string $room, string $event, array $payload, ?string $socketId = null): RoomMessage
    {
        if ($this->authorizer->join($user, $room) === false) {
            throw new AuthorizationException("You may not broadcast to room [{$room}].");
        }

        $id = $user->getAuthIdentifier();
        $channel = str_replace('{room}', $room, (string) $this->config->get('realtime.channels.room', 'realtime.room.{room}'));

        $message = new RoomMessage($channel, $event, $payload, is_int($id) || is_string($id) ? $id : (string) $id, $socketId);
        $this->events->dispatch($message);

        return $message;
    }
}
