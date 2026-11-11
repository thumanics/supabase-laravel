<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Publications;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use RuntimeException;
use stdClass;

/**
 * The publications an administrator created from the Studio, stored in
 * `realtime_publications`. The ones of config('realtime.publications') are
 * never stored here: the config stays the read-only source for them.
 */
class StoredPublications
{
    public const TABLE = 'realtime_publications';

    public function __construct(
        protected ConnectionResolverInterface $db,
        protected Repository $config,
    ) {}

    /**
     * Rows as `Publication::fromConfig()` options, keyed by table. Empty
     * until the migration ran (the outbox migration reads the registry
     * first): checked in the catalog, so a missing relation never aborts
     * the transaction of the caller.
     *
     * @return array<string, array{events: list<string>, visibility: string, hidden: list<string>}>
     */
    public function all(): array
    {
        if (! $this->exists()) {
            return [];
        }

        $publications = [];

        foreach ($this->connection()->table(self::TABLE)->orderBy('table_name')->get() as $row) {
            if (! $row instanceof stdClass) {
                continue;
            }

            $publications[(string) $row->table_name] = [
                'events' => $this->strings($row->events),
                'visibility' => (string) $row->visibility,
                'hidden' => $this->strings($row->hidden),
            ];
        }

        return $publications;
    }

    public function has(string $table): bool
    {
        return $this->exists() && $this->connection()->table(self::TABLE)->where('table_name', $table)->exists();
    }

    /**
     * @param  list<string>  $events
     * @param  list<string>  $hidden
     */
    public function store(string $table, array $events, string $visibility, array $hidden, int|string|null $createdBy): void
    {
        $this->connection()->table(self::TABLE)->insert([
            'table_name' => $table,
            'events' => json_encode(array_values($events), JSON_THROW_ON_ERROR),
            'visibility' => $visibility,
            'hidden' => json_encode(array_values($hidden), JSON_THROW_ON_ERROR),
            'created_by' => is_numeric($createdBy) ? (int) $createdBy : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function delete(string $table): bool
    {
        return $this->connection()->table(self::TABLE)->where('table_name', $table)->delete() > 0;
    }

    public function connection(): Connection
    {
        $name = $this->config->get('realtime.connection');
        $connection = $this->db->connection(is_string($name) && $name !== '' ? $name : null);

        if (! $connection instanceof Connection) {
            throw new RuntimeException('realtime: publications need a PDO connection.');
        }

        return $connection;
    }

    private function exists(): bool
    {
        return $this->connection()->getSchemaBuilder()->hasTable(self::TABLE);
    }

    /**
     * @return list<string>
     */
    private function strings(mixed $json): array
    {
        $values = is_string($json) ? json_decode($json, true) : $json;

        return is_array($values) ? array_values(array_map('strval', $values)) : [];
    }
}
