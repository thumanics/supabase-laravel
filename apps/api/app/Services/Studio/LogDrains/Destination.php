<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains;

/**
 * Where a drain ships its events. An event is the array built by
 * LogDrainEvents::fromRow().
 *
 * @phpstan-type Event array{id: int, timestamp: string, timestamp_ns: string, source: string, level: string, level_value: int, message: string, context: array<array-key, mixed>, app: string, env: string}
 */
interface Destination
{
    /**
     * @param  list<array<string, mixed>>  $events
     *
     * @throws DeliveryFailed
     */
    public function send(array $events): void;

    /** Events per run for this destination (at most studio.log_drains.batch_size). */
    public function batchSize(): int;
}
