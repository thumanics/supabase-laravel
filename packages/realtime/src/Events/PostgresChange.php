<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * One database change, broadcast to the channels the dispatcher resolved.
 * Broadcast immediately: the listener is already a background process, a
 * queue hop would only add latency.
 *
 * Payload shaped like Supabase's (database webhooks / postgres_changes):
 * https://supabase.com/docs/guides/database/webhooks#payload
 *
 *   {type: INSERT|UPDATE|DELETE, schema, table, commit_timestamp, record, old_record}
 */
final class PostgresChange implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets;

    /**
     * @param  list<Channel>  $channels
     * @param  array{type: string, schema: string, table: string, commit_timestamp: string, record: array<string, mixed>|null, old_record: array<string, mixed>|null}  $payload
     */
    public function __construct(
        public readonly array $channels,
        public readonly string $name,
        public readonly array $payload,
    ) {}

    /**
     * @return list<Channel>
     */
    public function broadcastOn(): array
    {
        return $this->channels;
    }

    public function broadcastAs(): string
    {
        return $this->name;
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return $this->payload;
    }

    public function table(): string
    {
        return $this->payload['table'];
    }

    public function type(): string
    {
        return $this->payload['type'];
    }

    /**
     * @return list<string>
     */
    public function channelNames(): array
    {
        return array_map(static fn (Channel $channel): string => (string) $channel, $this->channels);
    }
}
