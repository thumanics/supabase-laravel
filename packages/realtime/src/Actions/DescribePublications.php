<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Actions;

use Illuminate\Contracts\Config\Repository;
use SupabaseLaravel\Realtime\Publications\Publication;
use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Realtime\Schema\PublicationSchema;
use SupabaseLaravel\Realtime\Subscriptions\SubscriptionStore;

/**
 * What the Studio shows about the publications: each published table with
 * its source (config = read-only, database = created from the Studio), the
 * events its trigger really captures, its live subscribers; the tables
 * that can still be published and the open rooms.
 *
 * @phpstan-type Row array{table: string, events: list<string>, visibility: string, hidden: list<string>, source: string, read_only: bool, table_exists: bool, trigger_events: list<string>|null, subscribers: int}
 */
final class DescribePublications
{
    public function __construct(
        private readonly PublicationRegistry $registry,
        private readonly PublicationSchema $schema,
        private readonly SubscriptionStore $subscriptions,
        private readonly Repository $config,
    ) {}

    /**
     * @return list<Row>
     */
    public function publications(): array
    {
        $triggers = $this->schema->published();
        $subscribers = $this->subscriptions->countsByTable();
        $existing = $this->tables();
        $rows = [];

        foreach ($this->registry->all() as $publication) {
            $rows[] = $this->row(
                $publication,
                in_array($publication->table, $existing, true),
                $triggers[$publication->table] ?? null,
                $subscribers[$publication->table] ?? 0,
            );
        }

        return $rows;
    }

    /**
     * @param  list<string>|null  $triggerEvents
     * @return Row
     */
    public function row(Publication $publication, bool $exists = true, ?array $triggerEvents = null, int $subscribers = 0): array
    {
        $source = $this->registry->source($publication->table) ?? PublicationRegistry::SOURCE_DATABASE;

        return [
            'table' => $publication->table,
            'events' => $publication->events,
            'visibility' => $publication->visibility,
            'hidden' => $publication->hidden,
            'source' => $source,
            'read_only' => $source === PublicationRegistry::SOURCE_CONFIG,
            'table_exists' => $exists,
            'trigger_events' => $triggerEvents,
            'subscribers' => $subscribers,
        ];
    }

    /**
     * Tables of the schema that are neither published, reserved nor
     * unpublishable (config('realtime.unpublishable')).
     *
     * @return list<string>
     */
    public function publishable(): array
    {
        $excluded = [...$this->registry->reservedTables(), ...$this->registry->tables()];

        return array_values(array_filter(
            $this->tables(),
            fn (string $table): bool => ! in_array($table, $excluded, true) && ! $this->registry->unpublishable($table),
        ));
    }

    /**
     * Rooms the default authorizer admits (names or `*` patterns).
     *
     * @return list<string>
     */
    public function openRooms(): array
    {
        return array_values(array_map('strval', (array) $this->config->get('realtime.rooms.open', [])));
    }

    /**
     * Tables of the `public` schema, without the connection prefix.
     *
     * @return list<string>
     */
    private function tables(): array
    {
        $prefix = $this->schema->prefix();
        $tables = [];

        foreach ($this->schema->connection()->getSchemaBuilder()->getTables() as $table) {
            if (($table['schema'] ?? 'public') !== 'public') {
                continue;
            }

            $name = (string) $table['name'];
            $tables[] = $prefix !== '' && str_starts_with($name, $prefix) ? substr($name, strlen($prefix)) : $name;
        }

        sort($tables);

        return $tables;
    }
}
