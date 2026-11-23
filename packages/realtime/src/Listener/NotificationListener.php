<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Listener;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use PDO;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SupabaseLaravel\Realtime\Broadcasting\ChangeDispatcher;
use SupabaseLaravel\Realtime\Broadcasts\BroadcastMessage;
use SupabaseLaravel\Realtime\Broadcasts\BroadcastStore;
use SupabaseLaravel\Realtime\Events\DatabaseBroadcast;
use SupabaseLaravel\Realtime\Outbox\OutboxEntry;
use SupabaseLaravel\Realtime\Outbox\OutboxRepository;
use SupabaseLaravel\Realtime\Subscriptions\SubscriptionStore;
use SupabaseLaravel\Realtime\Support\Sql;

/**
 * The consumer of the outbox. `drain()` broadcasts every pending change;
 * `listen()` drains at start-up, then on every NOTIFY and at least every
 * `interval` seconds, so nothing captured while it was down is lost and a
 * missed notification only delays a change.
 *
 * LISTEN runs on a dedicated connection cloned from the outbox one: a
 * NOTIFY subscription is only registered at commit, so it must never share
 * a transaction with the checks and the marks of the drain.
 */
class NotificationListener
{
    public const LISTEN_CONNECTION = 'realtime-listen';

    /** Notifications received by the current listen() call. */
    public int $notifications = 0;

    /** Changes handed to the dispatcher by this instance. */
    public int $processed = 0;

    public function __construct(
        protected OutboxRepository $outbox,
        protected ChangeDispatcher $dispatcher,
        protected SubscriptionStore $subscriptions,
        protected DatabaseManager $db,
        protected Repository $config,
        protected LoggerInterface $log,
        protected ?BroadcastStore $broadcasts = null,
    ) {}

    /**
     * Broadcast every pending change, batch after batch, then prune the
     * published rows and the expired subscriptions. Returns the number of
     * changes handed to the dispatcher.
     */
    public function drain(): int
    {
        $count = 0;
        $afterId = 0;

        do {
            $this->dispatcher->flush();
            ['claimed' => $claimed, 'last_id' => $afterId] = $this->outbox->drain(function (OutboxEntry $entry): void {
                $this->dispatcher->dispatch($entry);
            }, $afterId, function (array $entries): void {
                /** @var list<OutboxEntry> $entries */
                $this->dispatcher->prime($entries);
            });
            $count += $claimed;
        } while ($claimed >= $this->outbox->batchSize());

        // The consumers that gather a batch send what is left of it.
        $this->dispatcher->flush();

        $this->outbox->prune();
        $this->subscriptions->prune();

        // Broadcast from the Database: what realtime.send() wrote goes to
        // the channel of its topic, once; the rows stay for the replay.
        if ($this->broadcasts !== null) {
            $count += $this->broadcasts->drain(static function (BroadcastMessage $message): void {
                event(new DatabaseBroadcast($message));
            });
        }

        $this->processed += $count;

        return $count;
    }

    /**
     * Block on LISTEN until $tick returns false. $tick is called before each
     * wait (at most every second) with this listener and the iteration
     * number, so a command can stop on a timeout or a signal, and a test can
     * commit a write while the loop is waiting.
     *
     * @param  (Closure(self, int): (bool|null))|null  $tick
     */
    public function listen(?int $interval = null, ?Closure $tick = null): void
    {
        $interval = max(1, $interval ?? (int) $this->config->get('realtime.listen.interval', 30));
        $channel = Sql::name((string) $this->config->get('realtime.outbox.channel', 'realtime'));

        $pdo = $this->listenConnection()->getPdo();
        $pdo->exec('LISTEN '.Sql::identifier($channel));
        $this->notifications = 0;
        $this->drain();
        $lastDrain = time();
        $iteration = 0;

        try {
            while (true) {
                if ($tick !== null && $tick($this, ++$iteration) === false) {
                    return;
                }

                if ($this->waitForNotification($pdo, 1000)) {
                    $this->notifications++;
                    // One NOTIFY per written row: swallow the burst, drain once.
                    while ($this->waitForNotification($pdo, 0)) {
                        $this->notifications++;
                    }

                    $this->drain();
                    $lastDrain = time();

                    continue;
                }

                if (time() - $lastDrain >= $interval) {
                    $this->drain();
                    $lastDrain = time();
                }
            }
        } finally {
            try {
                $pdo->exec('UNLISTEN *');
            } catch (\Throwable) {
                // Connection gone: nothing to unlisten.
            }
        }
    }

    protected function waitForNotification(PDO $pdo, int $milliseconds): bool
    {
        /** @var array<string, mixed>|false $notification */
        $notification = $pdo->pgsqlGetNotify(PDO::FETCH_ASSOC, $milliseconds);

        return $notification !== false;
    }

    /**
     * A connection of its own, cloned from the outbox connection's config.
     */
    protected function listenConnection(): Connection
    {
        $base = $this->config->get('realtime.connection');
        $base = is_string($base) && $base !== '' ? $base : (string) $this->config->get('database.default');

        /** @var array<string, mixed> $settings */
        $settings = (array) $this->config->get("database.connections.{$base}", []);

        if (($settings['driver'] ?? null) !== 'pgsql') {
            throw new RuntimeException("realtime: connection [{$base}] is not PostgreSQL, LISTEN/NOTIFY is unavailable.");
        }

        $connection = $this->db->connectUsing(self::LISTEN_CONNECTION, $settings, true);

        if (! $connection instanceof Connection) {
            throw new RuntimeException('realtime: the listen connection is not a PDO connection.');
        }

        return $connection;
    }
}
