<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PresenceChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A message relayed by the server from one member of a room to the others
 * (POST /realtime/v1/broadcast), the equivalent of Supabase's Broadcast
 * sent through its REST endpoint
 * (https://supabase.com/docs/guides/realtime/broadcast#send-messages-using-rest-api).
 * The sender's socket is excluded when given (`socket_id`), like toOthers().
 */
final class RoomMessage implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly string $channel,
        public readonly string $event,
        public readonly array $payload,
        public readonly int|string $from,
        ?string $socketId = null,
    ) {
        $this->socket = $socketId;
    }

    public function broadcastOn(): PresenceChannel
    {
        return new PresenceChannel($this->channel);
    }

    public function broadcastAs(): string
    {
        return $this->event;
    }

    /**
     * @return array{payload: array<string, mixed>, from: int|string}
     */
    public function broadcastWith(): array
    {
        return ['payload' => $this->payload, 'from' => $this->from];
    }
}
