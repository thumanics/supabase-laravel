<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use SupabaseLaravel\Realtime\Broadcasts\BroadcastMessage;

/**
 * A message sent from the database with realtime.send(), relayed by the
 * listener to the channel of its topic under its own event name.
 *
 * The payload carries the id of the stored message under the reserved
 * key `__id`: a client that also replays the channel drops what it
 * already received (the JS client strips the key).
 */
final class DatabaseBroadcast implements ShouldBroadcastNow
{
    use Dispatchable;

    public const ID_KEY = '__id';

    public function __construct(public readonly BroadcastMessage $message) {}

    public function broadcastOn(): Channel
    {
        return new Channel($this->message->channel);
    }

    public function broadcastAs(): string
    {
        return $this->message->event;
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [...$this->message->payload, self::ID_KEY => $this->message->id];
    }
}
