<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Broadcasts;

use Closure;
use DateTimeInterface;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use SupabaseLaravel\Realtime\Schema\BroadcastSchema;
use Throwable;

/**
 * The messages sent with realtime.send(): relayed once by the listener
 * (claimed with FOR UPDATE SKIP LOCKED, like the outbox), then kept for
 * the replay of a private channel until the retention prunes them.
 */
class BroadcastStore
{
    public function __construct(
        protected BroadcastSchema $schema,
        protected Repository $config,
    ) {}

    public function schema(): BroadcastSchema
    {
        return $this->schema;
    }

    /**
     * Hand every pending message to the callback, in id order. A callback
     * that throws leaves the message pending (attempts + error recorded)
     * until `realtime.outbox.max_attempts`.
     *
     * @param  Closure(BroadcastMessage): void  $callback
     */
    public function drain(Closure $callback): int
    {
        $connection = $this->schema->connection();
        $batch = max(1, (int) $this->config->get('realtime.outbox.batch', 200));
        $count = 0;
        $afterId = 0;

        do {
            $claimed = (int) $connection->transaction(function () use ($connection, $callback, $batch, &$afterId): int {
                $rows = $this->table($connection)
                    ->whereNull('published_at')
                    ->where('attempts', '<', $this->maxAttempts())
                    ->where('id', '>', $afterId)
                    ->orderBy('id')
                    ->limit($batch)
                    ->lock('for update skip locked')
                    ->get();

                foreach ($rows as $row) {
                    $message = BroadcastMessage::fromRow($row);
                    $afterId = $message->id;

                    try {
                        $callback($message);
                        $this->table($connection)->where('id', $message->id)->update([
                            'published_at' => $connection->raw('clock_timestamp()'),
                            'last_error' => null,
                        ]);
                    } catch (Throwable $exception) {
                        $this->table($connection)->where('id', $message->id)->update([
                            'attempts' => (int) $row->attempts + 1,
                            'last_error' => mb_substr(get_class($exception).': '.$exception->getMessage(), 0, 2000),
                        ]);
                    }
                }

                return $rows->count();
            });

            $count += $claimed;
        } while ($claimed >= $batch);

        return $count;
    }

    /**
     * The last `$limit` private messages of ONE channel relayed after
     * `$since`, oldest first. Only what was already relayed: a message
     * still pending reaches the client live. The window never goes back
     * further than the retention.
     *
     * @return list<BroadcastMessage>
     */
    public function replay(string $channel, DateTimeInterface $since, int $limit): array
    {
        $floor = Carbon::now()->subDays($this->retentionDays());
        $from = Carbon::instance($since)->max($floor);

        $rows = $this->table($this->schema->connection())
            ->where('topic', $channel)
            ->where('private', true)
            ->whereNotNull('published_at')
            ->where('published_at', '>', $from->format('Y-m-d H:i:s.uP'))
            ->orderByDesc('id')
            ->limit(max(1, min($limit, $this->maxReplayLimit())))
            ->get();

        return array_values($rows->reverse()->map(static fn (object $row): BroadcastMessage => BroadcastMessage::fromRow($row))->all());
    }

    /**
     * Delete the messages older than the retention, relayed or not.
     */
    public function prune(): int
    {
        return $this->table($this->schema->connection())
            ->whereRaw('created_at < now() - make_interval(days => ?)', [$this->retentionDays()])
            ->delete();
    }

    /**
     * @return array{stored: int, pending: int, failed: int, retention_days: int, max_replay_limit: int}
     */
    public function stats(): array
    {
        $connection = $this->schema->connection();

        return [
            'stored' => $this->table($connection)->count(),
            'pending' => $this->table($connection)->whereNull('published_at')->where('attempts', '<', $this->maxAttempts())->count(),
            'failed' => $this->table($connection)->whereNull('published_at')->where('attempts', '>=', $this->maxAttempts())->count(),
            'retention_days' => $this->retentionDays(),
            'max_replay_limit' => $this->maxReplayLimit(),
        ];
    }

    public function retentionDays(): int
    {
        return max(1, (int) $this->config->get('realtime.broadcast.retention_days', 3));
    }

    public function maxReplayLimit(): int
    {
        return max(1, (int) $this->config->get('realtime.broadcast.replay.max_limit', 100));
    }

    public function defaultReplayLimit(): int
    {
        return max(1, min($this->maxReplayLimit(), (int) $this->config->get('realtime.broadcast.replay.default_limit', 25)));
    }

    protected function maxAttempts(): int
    {
        return max(1, (int) $this->config->get('realtime.outbox.max_attempts', 5));
    }

    protected function table(Connection $connection): Builder
    {
        return $connection->table($this->schema->table());
    }
}
