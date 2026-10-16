<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Broadcasting;

use Illuminate\Support\Carbon;
use SupabaseLaravel\Realtime\Contracts\Visibility;
use SupabaseLaravel\Realtime\Outbox\OutboxEntry;
use SupabaseLaravel\Realtime\Publications\Publication;

/**
 * Turns an outbox entry into the broadcast payload, keeping only the
 * columns a subscriber may read: the ones the authenticated role can
 * SELECT (column privileges, like Supabase's WAL reader) minus the
 * publication's `hidden` list.
 */
class PayloadBuilder
{
    /** @var array<string, list<string>> readable columns per table, for one drain pass */
    private array $columns = [];

    public function __construct(protected Visibility $visibility) {}

    /**
     * @return array{type: string, schema: string, table: string, commit_timestamp: string, record: array<string, mixed>|null, old_record: array<string, mixed>|null}
     */
    public function build(OutboxEntry $entry, Publication $publication): array
    {
        return [
            'type' => $entry->operation,
            'schema' => $entry->schema,
            'table' => $entry->table,
            'commit_timestamp' => Carbon::parse($entry->createdAt)->toISOString() ?? $entry->createdAt,
            'record' => $entry->record === null ? null : $this->filter($entry->record, $publication),
            'old_record' => $entry->oldRecord === null ? null : $this->filter($entry->oldRecord, $publication),
        ];
    }

    /**
     * Forget the cached column privileges (start of a drain pass).
     */
    public function flush(): void
    {
        $this->columns = [];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function filter(array $row, Publication $publication): array
    {
        $readable = $this->columns[$publication->table] ??= $this->visibility->readableColumns($publication->table);
        $filtered = [];

        // In table order: jsonb reorders keys by length then by name.
        foreach (array_diff($readable, $publication->hidden) as $column) {
            if (array_key_exists($column, $row)) {
                $filtered[$column] = $row[$column];
            }
        }

        return $filtered;
    }
}
