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
 * path would have sent to each member. The changes of a batch leave in one
 * request.
 */
class PhoenixChatConsumer implements ChangeConsumer
{
    public const TABLE = 'chat_messages';

    private const BATCH = 100;

    /** @var list<array{0: string, 1: array<string, mixed>}> */
    private array $pending = [];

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
            $this->pending[] = [$channelId, $this->payloads->build($entry, $publication)];
        }

        if (count($this->pending) >= self::BATCH) {
            $this->flush();
        }
    }

    /**
     * Sends what the batch gathered: the listener calls it between two
     * batches and at the end of a drain, so a lone message leaves at once.
     */
    public function flush(): void
    {
        if ($this->pending === []) {
            return;
        }

        $changes = $this->pending;
        $this->pending = [];
        $this->phoenix->broadcastMany($changes);
    }
}
