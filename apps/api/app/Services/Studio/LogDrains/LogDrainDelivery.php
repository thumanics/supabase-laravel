<?php

declare(strict_types=1);

namespace App\Services\Studio\LogDrains;

use App\Models\LogDrain;
use Illuminate\Database\Query\Builder;
use Throwable;

/**
 * Ships the next batch of the buffer to one drain and keeps its books: the
 * cursor (last event id shipped or dropped), the last attempt, success and
 * error, the failures in a row and the exponential backoff.
 *
 * Nothing here throws and nothing here logs: it runs with the buffer closed
 * (LogDrainBuffer::suspended), so an error of a destination is only written
 * to the last_error of its drain, never exported again.
 */
final class LogDrainDelivery
{
    public function __construct(private readonly DestinationFactory $destinations) {}

    /**
     * @return array{status: string, events: int, error: string|null}
     */
    public function deliver(LogDrain $drain, bool $ignoreBackoff = false): array
    {
        return LogDrainBuffer::suspended(function () use ($drain, $ignoreBackoff): array {
            try {
                return $this->run($drain, $ignoreBackoff);
            } catch (Throwable $e) {
                return $this->fail($drain, $this->scrub($drain, $e->getMessage()), true, 0);
            }
        });
    }

    /**
     * One synthetic event, outside the buffer and the cursor.
     *
     * @return array{ok: bool, message: string}
     */
    public function test(LogDrain $drain): array
    {
        return LogDrainBuffer::suspended(function () use ($drain): array {
            try {
                $this->destinations->make($drain)->send([LogDrainEvents::test()]);

                return ['ok' => true, 'message' => 'ok'];
            } catch (Throwable $e) {
                return ['ok' => false, 'message' => $this->scrub($drain, $e->getMessage())];
            }
        });
    }

    /**
     * @return array{status: string, events: int, error: string|null}
     */
    private function run(LogDrain $drain, bool $ignoreBackoff): array
    {
        if (! $ignoreBackoff && $drain->next_attempt_at !== null && $drain->next_attempt_at->isFuture()) {
            return ['status' => 'waiting', 'events' => 0, 'error' => $drain->last_error];
        }

        $destination = $this->destinations->make($drain);
        $limit = max(1, min((int) config('studio.log_drains.batch_size', 500), $destination->batchSize()));
        $newest = (int) $this->settled(LogDrainBuffer::events())->max('id');

        if ($newest <= $drain->cursor_id) {
            return ['status' => 'idle', 'events' => 0, 'error' => null];
        }

        $minimum = LogDrainBuffer::levelValue($drain->min_level);
        $rows = $this->settled(LogDrainBuffer::events())
            ->where('id', '>', $drain->cursor_id)
            ->where('id', '<=', $newest)
            ->whereIn('source', $drain->sources)
            ->where(function ($query) use ($minimum): void {
                $query->where('source', '<>', 'application')->orWhere('level', '>=', $minimum);
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($rows->isEmpty()) {
            $drain->cursor_id = $newest;
            $drain->save();

            return ['status' => 'idle', 'events' => 0, 'error' => null];
        }

        $events = $rows->map(static fn (object $row): array => LogDrainEvents::fromRow($row))->all();

        $drain->last_attempt_at = now();

        try {
            $destination->send($events);
        } catch (DeliveryFailed $e) {
            $this->advance($drain, $events, $e->delivered);

            return $this->fail($drain, $this->scrub($drain, $e->getMessage()), $e->retryable, count($events) - $e->delivered, (int) end($events)['id']);
        }

        // A short batch means that nothing else matched up to $newest.
        $drain->cursor_id = count($events) < $limit ? $newest : (int) end($events)['id'];
        $drain->delivered_total += count($events);
        $drain->last_success_at = now();
        $drain->last_error = null;
        $drain->consecutive_failures = 0;
        $drain->next_attempt_at = null;
        $drain->save();

        return ['status' => 'sent', 'events' => count($events), 'error' => null];
    }

    /**
     * Only the rows inserted more than `settle_seconds` ago are shipped: ids
     * come from a sequence, so a row with a lower id than one already shipped
     * may still be uncommitted (a long transaction when the buffer shares the
     * caller's connection) and the cursor would skip it for good.
     */
    private function settled(Builder $query): Builder
    {
        $seconds = max(0, (int) config('studio.log_drains.settle_seconds', 5));

        return $seconds === 0 ? $query : $query->whereRaw("created_at < now() - (? * interval '1 second')", [$seconds]);
    }

    /**
     * @param  list<array<string, mixed>>  $events
     */
    private function advance(LogDrain $drain, array $events, int $delivered): void
    {
        if ($delivered > 0) {
            $drain->cursor_id = (int) $events[$delivered - 1]['id'];
            $drain->delivered_total += $delivered;
        }
    }

    /**
     * @return array{status: string, events: int, error: string|null}
     */
    private function fail(LogDrain $drain, string $message, bool $retryable, int $pending, ?int $lastId = null): array
    {
        $drain->last_attempt_at = now();
        $drain->last_error = $message;

        if (! $retryable && $lastId !== null) {
            // The destination rejects this very payload for good: skip it.
            $drain->cursor_id = max($drain->cursor_id, $lastId);
            $drain->dropped_total += $pending;
            $drain->next_attempt_at = null;
            $drain->save();

            return ['status' => 'dropped', 'events' => $pending, 'error' => $message];
        }

        $drain->consecutive_failures++;
        $delay = min((int) config('studio.log_drains.max_backoff_seconds', 3600), 30 * (2 ** min($drain->consecutive_failures - 1, 12)));
        $drain->next_attempt_at = now()->addSeconds($delay);
        $drain->save();

        return ['status' => 'failed', 'events' => 0, 'error' => $message];
    }

    private function scrub(LogDrain $drain, string $message): string
    {
        foreach ($drain->secretValues() as $secret) {
            $message = str_replace($secret, '***', $message);
        }

        $message = trim((string) preg_replace('/\s+/', ' ', LogRedactor::text($message)));

        return mb_strlen($message) > 500 ? mb_substr($message, 0, 500).'…' : $message;
    }
}
