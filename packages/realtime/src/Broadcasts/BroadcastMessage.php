<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Broadcasts;

use Illuminate\Support\Carbon;

/**
 * One row of realtime_broadcasts: a message sent with realtime.send().
 * `channel` is the name the broadcaster knows (`private-<topic>` for a
 * private topic).
 */
final class BroadcastMessage
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public readonly int $id,
        public readonly string $channel,
        public readonly string $event,
        public readonly array $payload,
        public readonly bool $private,
        public readonly ?string $relayedAt,
    ) {}

    public static function fromRow(object $row): self
    {
        $values = (array) $row;
        $payload = $values['payload'] ?? [];
        $decoded = is_string($payload) ? json_decode($payload, true) : $payload;
        $relayed = $values['published_at'] ?? null;

        return new self(
            (int) ($values['id'] ?? 0),
            (string) ($values['topic'] ?? ''),
            (string) ($values['event'] ?? ''),
            is_array($decoded) ? $decoded : [],
            (bool) ($values['private'] ?? true),
            is_string($relayed) && $relayed !== '' ? Carbon::parse($relayed)->utc()->format('Y-m-d\TH:i:s.u\Z') : null,
        );
    }

    /**
     * @return array{id: int, event: string, payload: array<string, mixed>|object, relayed_at: string|null}
     */
    public function toReplay(): array
    {
        return [
            'id' => $this->id,
            'event' => $this->event,
            'payload' => $this->payload === [] ? (object) [] : $this->payload,
            'relayed_at' => $this->relayedAt,
        ];
    }
}
