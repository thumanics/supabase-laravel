<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime;

use Closure;
use SupabaseLaravel\Realtime\Contracts\ConnectionTerminator;
use SupabaseLaravel\Realtime\Listener\NotificationListener;
use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Realtime\Schema\PublicationSchema;
use SupabaseLaravel\Realtime\Subscriptions\SubscriptionStore;

/**
 * Entry point behind the Realtime facade: publications (migrations,
 * `realtime:sync`), subscriptions and the outbox consumer.
 */
class RealtimeManager
{
    public function __construct(
        protected PublicationSchema $schema,
        protected PublicationRegistry $registry,
        protected NotificationListener $listener,
        protected SubscriptionStore $subscriptions,
        protected ConnectionTerminator $terminator,
    ) {}

    /**
     * Install the capture trigger on a table (from a migration, after
     * Schema::create()). The table must also be declared in
     * config('realtime.publications') for its changes to be broadcast.
     *
     * @param  list<string>|null  $events  insert / update / delete (default: the config entry, or all)
     * @param  list<string>|null  $hidden  columns the outbox never stores (default: the config entry, or none)
     */
    public function publish(string $table, ?array $events = null, ?array $hidden = null): void
    {
        $this->schema->publish($table, $events, $hidden);
    }

    /**
     * Forget every table subscription of a user: call it when an account is
     * blocked, so no change is even checked for it any more (the listener
     * refuses an inactive account on every broadcast anyway).
     */
    /**
     * Close the websocket connections of a user on the realtime server
     * (Pusher `terminate_connections`): a blocked account stops receiving
     * anything at once, whatever its open channels. The Angular client then
     * fails to sign in again (/broadcasting/user-auth refuses it).
     *
     * @throws \Throwable network or API failure, for the caller to log
     */
    public function terminateConnections(int|string $userId): void
    {
        $this->terminator->terminate($userId);
    }

    public function forgetUser(int|string $userId): int
    {
        return $this->subscriptions->forgetUser($userId);
    }

    public function unpublish(string $table): void
    {
        $this->schema->unpublish($table);
    }

    /**
     * @return array<string, list<string>> table => events captured
     */
    public function published(): array
    {
        return $this->schema->published();
    }

    /**
     * @return array{published: list<string>, missing: list<string>, pruned: list<string>}
     */
    public function sync(bool $prune = false): array
    {
        return $this->schema->sync($prune);
    }

    public function publications(): PublicationRegistry
    {
        return $this->registry;
    }

    public function drain(): int
    {
        return $this->listener->drain();
    }

    /**
     * @param  (Closure(NotificationListener, int): (bool|null))|null  $tick
     */
    public function listen(?int $interval = null, ?Closure $tick = null): void
    {
        $this->listener->listen($interval, $tick);
    }
}
