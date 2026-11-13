<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Outbox;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use RuntimeException;
use Throwable;

/**
 * Pending changes, claimed in batches with `FOR UPDATE SKIP LOCKED` so two
 * listeners never broadcast the same change, and marked as published in the
 * claiming transaction. Delivery is at-least-once: a crash between the
 * broadcast and the mark replays the change (Supabase has the same
 * semantics on its WAL slot).
 */
class OutboxRepository
{
    public function __construct(
        protected ConnectionResolverInterface $db,
        protected Repository $config,
    ) {}

    /**
     * Claim the next pending batch after $afterId and hand each entry to the
     * callback, in id order. The callback returns normally when the change
     * was broadcast (the row is marked published) or throws (attempts +
     * error recorded; the row stays pending until `max_attempts`, retried by
     * a later pass, never by the same one). Returns the number of entries
     * handed out and the last id claimed.
     *
     * Each callback runs in a savepoint (nested transaction): a SQL error
     * while broadcasting, e.g. a published table dropped since, is rolled
     * back to the savepoint instead of aborting the claiming transaction
     * (25P02), so the failure can be recorded and the entry is left aside
     * after `max_attempts` rather than replayed by every pass for ever.
     *
     * @param  Closure(OutboxEntry): void  $callback
     * @return array{claimed: int, last_id: int}
     */
    public function drain(Closure $callback, int $afterId = 0, ?Closure $prepare = null): array
    {
        $connection = $this->connection();

        /** @var array{claimed: int, last_id: int} */
        return $connection->transaction(function () use ($connection, $callback, $afterId, $prepare): array {
            $rows = $this->pending($connection)
                ->where('id', '>', $afterId)
                ->orderBy('id')
                ->limit($this->batchSize())
                ->lock('for update skip locked')
                ->get();

            $lastId = $afterId;

            // The whole batch is known before its first entry is handled: the
            // caller may prepare what the entries have in common. A failure
            // there only costs the preparation, never the batch.
            if ($prepare !== null && $rows->isNotEmpty()) {
                try {
                    $connection->beginTransaction();
                    $prepare(array_values($rows->map(static fn (object $row): OutboxEntry => OutboxEntry::fromRow($row))->all()));
                    $connection->commit();
                } catch (Throwable) {
                    $connection->rollBack();
                }
            }

            foreach ($rows as $row) {
                $entry = OutboxEntry::fromRow($row);
                $lastId = $entry->id;

                try {
                    // An explicit savepoint rather than transaction(): on a
                    // deadlock or serialization failure the latter rethrows
                    // without ROLLBACK TO SAVEPOINT, which would leave the
                    // claiming transaction aborted and markFailed() failing.
                    $connection->beginTransaction();

                    try {
                        $callback($entry);
                        $connection->commit();
                    } catch (Throwable $exception) {
                        $connection->rollBack();

                        throw $exception;
                    }

                    $this->markPublished($connection, $entry);
                } catch (Throwable $exception) {
                    $this->markFailed($connection, $entry, $exception);
                }
            }

            return ['claimed' => $rows->count(), 'last_id' => $lastId];
        });
    }

    public function batchSize(): int
    {
        return max(1, (int) $this->config->get('realtime.outbox.batch', 200));
    }

    public function countPending(): int
    {
        return $this->pending($this->connection())->count();
    }

    /**
     * State of the outbox for the Studio: `pending` still to broadcast
     * (retries included), `failed` left aside after `max_attempts`,
     * `published` kept until the retention prunes them.
     *
     * @return array{pending: int, failed: int, published: int, oldest_pending_at: string|null, max_attempts: int}
     */
    public function stats(): array
    {
        $connection = $this->connection();
        $oldest = $this->pending($connection)->min('created_at');

        return [
            'pending' => $this->pending($connection)->count(),
            'failed' => $this->abandoned($connection)->count(),
            'published' => $this->table($connection)->whereNotNull('published_at')->count(),
            'oldest_pending_at' => is_string($oldest) ? Carbon::parse($oldest)->toIso8601String() : null,
            'max_attempts' => $this->maxAttempts(),
        ];
    }

    /**
     * The unpublished changes whose last broadcast failed, newest first:
     * what was tried, how often and why (never the captured row).
     *
     * @return list<array{id: int, table: string, operation: string, attempts: int, abandoned: bool, last_error: string, created_at: string}>
     */
    public function failures(int $limit = 20): array
    {
        $max = $this->maxAttempts();
        $failures = [];

        $rows = $this->table($this->connection())
            ->whereNull('published_at')
            ->whereNotNull('last_error')
            ->orderByDesc('id')
            ->limit(max(1, $limit))
            ->get(['id', 'table_name', 'operation', 'attempts', 'last_error', 'created_at']);

        foreach ($rows as $row) {
            $failures[] = [
                'id' => (int) $row->id,
                'table' => (string) $row->table_name,
                'operation' => (string) $row->operation,
                'attempts' => (int) $row->attempts,
                'abandoned' => (int) $row->attempts >= $max,
                'last_error' => (string) $row->last_error,
                'created_at' => Carbon::parse((string) $row->created_at)->toIso8601String(),
            ];
        }

        return $failures;
    }

    /**
     * Delete the published rows older than the retention.
     */
    public function prune(): int
    {
        $minutes = max(1, (int) $this->config->get('realtime.outbox.retention_minutes', 60 * 24));

        return $this->table($this->connection())
            ->whereNotNull('published_at')
            ->whereRaw('published_at < now() - make_interval(mins => ?)', [$minutes])
            ->delete();
    }

    public function connection(): Connection
    {
        $name = $this->config->get('realtime.connection');
        $connection = $this->db->connection(is_string($name) && $name !== '' ? $name : null);

        if (! $connection instanceof Connection) {
            throw new RuntimeException('realtime: the outbox needs a PDO connection.');
        }

        return $connection;
    }

    public function tableName(): string
    {
        return (string) $this->config->get('realtime.outbox.table', 'realtime_outbox');
    }

    protected function pending(ConnectionInterface $connection): Builder
    {
        return $this->table($connection)
            ->whereNull('published_at')
            ->where('attempts', '<', $this->maxAttempts());
    }

    protected function abandoned(ConnectionInterface $connection): Builder
    {
        return $this->table($connection)
            ->whereNull('published_at')
            ->where('attempts', '>=', $this->maxAttempts());
    }

    protected function markPublished(ConnectionInterface $connection, OutboxEntry $entry): void
    {
        $this->table($connection)->where('id', $entry->id)->update([
            'published_at' => $connection->raw('clock_timestamp()'),
            'last_error' => null,
        ]);
    }

    protected function markFailed(ConnectionInterface $connection, OutboxEntry $entry, Throwable $exception): void
    {
        $this->table($connection)->where('id', $entry->id)->update([
            'attempts' => $entry->attempts + 1,
            'last_error' => mb_substr(get_class($exception).': '.$exception->getMessage(), 0, 2000),
        ]);
    }

    protected function table(ConnectionInterface $connection): Builder
    {
        return $connection->table($this->tableName());
    }

    protected function maxAttempts(): int
    {
        return max(1, (int) $this->config->get('realtime.outbox.max_attempts', 5));
    }
}
