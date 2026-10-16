<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime;

use Closure;
use SupabaseLaravel\Realtime\Listener\NotificationListener;
use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Realtime\Schema\PublicationSchema;

/**
 * Entry point behind the Realtime facade: publications (migrations,
 * `realtime:sync`) and the outbox consumer.
 */
class RealtimeManager
{
    public function __construct(
        protected PublicationSchema $schema,
        protected PublicationRegistry $registry,
        protected NotificationListener $listener,
    ) {}

    /**
     * Install the capture trigger on a table (from a migration, after
     * Schema::create()). The table must also be declared in
     * config('realtime.publications') for its changes to be broadcast.
     *
     * @param  list<string>|null  $events  insert / update / delete (default: the config entry, or all)
     */
    public function publish(string $table, ?array $events = null): void
    {
        $this->schema->publish($table, $events);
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
