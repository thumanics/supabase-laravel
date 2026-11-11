<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Subscriptions;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/**
 * Who joined which table channel. Recorded when /broadcasting/auth
 * authorises private-realtime.{table}; read by the listener to know whose
 * visibility to check for a row-level table. Supabase keeps the same
 * information in realtime.subscription (https://github.com/supabase/walrus).
 *
 * The Pusher protocol does not report a socket leaving a private channel, so
 * a subscription expires after `realtime.subscriptions.ttl_minutes`; a stale
 * one only costs a visibility check and a broadcast on a per-user channel
 * nobody listens to (never a leak: that channel is the user's own). An
 * account blocked meanwhile is refused by the dispatcher on every broadcast
 * and forgotten here (forgetUser) by the code that blocks it.
 */
class SubscriptionStore
{
    public function __construct(
        protected ConnectionResolverInterface $db,
        protected Repository $config,
    ) {}

    public function record(int|string $userId, string $table, string $socketId): void
    {
        $this->table()->upsert(
            [['user_id' => $userId, 'table_name' => $table, 'socket_id' => $socketId, 'created_at' => now()]],
            ['socket_id', 'table_name'],
            ['user_id', 'created_at'],
        );
    }

    /**
     * Distinct ids of the users subscribed to the table (expired ones excluded).
     *
     * @return list<int|string>
     */
    public function subscribers(string $table): array
    {
        $ids = $this->live()
            ->where('table_name', $table)
            ->distinct()
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(static fn (mixed $id): int|string => is_numeric($id) ? (int) $id : (string) $id)
            ->all();

        return array_values($ids);
    }

    /**
     * Live subscribers per table (distinct users), for the Studio.
     *
     * @return array<string, int>
     */
    public function countsByTable(): array
    {
        $counts = [];

        $rows = $this->live()
            ->selectRaw('table_name, count(distinct user_id) as subscribers')
            ->groupBy('table_name')
            ->get();

        foreach ($rows as $row) {
            $counts[(string) $row->table_name] = (int) $row->subscribers;
        }

        return $counts;
    }

    public function forget(string $socketId): int
    {
        return $this->table()->where('socket_id', $socketId)->delete();
    }

    /**
     * Every subscription of a user, whatever the socket: an account that is
     * blocked must not keep a live subscription for up to the TTL.
     */
    public function forgetUser(int|string $userId): int
    {
        return $this->table()->where('user_id', $userId)->delete();
    }

    public function prune(): int
    {
        return $this->table()
            ->whereRaw('created_at < now() - make_interval(mins => ?)', [$this->ttl()])
            ->delete();
    }

    public function tableName(): string
    {
        return (string) $this->config->get('realtime.subscriptions.table', 'realtime_subscriptions');
    }

    protected function live(): Builder
    {
        return $this->table()
            ->whereRaw('created_at >= now() - make_interval(mins => ?)', [$this->ttl()]);
    }

    protected function ttl(): int
    {
        return max(1, (int) $this->config->get('realtime.subscriptions.ttl_minutes', 60 * 24));
    }

    protected function table(): Builder
    {
        return $this->connection()->table($this->tableName());
    }

    protected function connection(): ConnectionInterface
    {
        $name = $this->config->get('realtime.connection');

        return $this->db->connection(is_string($name) && $name !== '' ? $name : null);
    }
}
