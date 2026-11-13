<?php

declare(strict_types=1);

namespace App\Services\Chat;

use SupabaseLaravel\Realtime\Broadcasting\PayloadBuilder;
use SupabaseLaravel\Realtime\Contracts\ChangeConsumer;
use SupabaseLaravel\Realtime\Outbox\OutboxEntry;
use SupabaseLaravel\Realtime\Publications\Publication;

/**
 * Consumer of the realtime outbox: every change of chat_messages (written
 * by the API or by a trigger: reaction, pin, reply count) goes to the room
 * of its channel on the Phoenix server, with the same payload the Pusher
 * path would have sent to each member.
 */
class PhoenixChatConsumer implements ChangeConsumer
{
    public const TABLE = 'chat_messages';

    public function __construct(
        private readonly PhoenixRealtime $phoenix,
        private readonly PayloadBuilder $payloads,
    ) {}

    public function consume(OutboxEntry $entry, Publication $publication): void
    {
        if ($entry->table !== self::TABLE || $entry->schema !== 'public') {
            return;
        }

        $channelId = $entry->record['channel_id'] ?? $entry->oldRecord['channel_id'] ?? null;

        if (is_string($channelId) && $channelId !== '') {
            $this->phoenix->broadcast($channelId, $this->payloads->build($entry, $publication));
        }
    }

    public function flush(): void {}
}
