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
 * publication's `hidden` list (already absent from the outbox, kept here as
 * a second line).
 *
 * `old_record` of an UPDATE / DELETE:
 *  - `row` visibility: the primary key only, whatever the REPLICA IDENTITY
 *    of the table. The old row was never checked against anybody's policies
 *    (a DELETE cannot be, an UPDATE is checked on its NEW row): sending it
 *    would hand the previous owner's data to the new one, or the whole
 *    deleted row to every subscriber;
 *  - `table` visibility: every subscriber may read every row, so the old
 *    row as the trigger captured it (the key, or the full row with
 *    `REPLICA IDENTITY FULL`, like Supabase).
 *
 * `commit_timestamp` keeps Supabase's name (the clients and the future
 * Angular RealtimeClient read that key) but is the instant the capture
 * trigger ran inside the writer's transaction (clock_timestamp()), not the
 * commit: a long transaction is reported earlier than its commit, and two
 * changes may be ordered differently by that instant and by their commit.
 * Order by the outbox id (the claim order) when it matters.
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
            'old_record' => $this->oldRecord($entry, $publication),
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
     * @return array<string, mixed>|null
     */
    protected function oldRecord(OutboxEntry $entry, Publication $publication): ?array
    {
        if ($entry->oldRecord === null) {
            return null;
        }

        if ($publication->isRowLevel()) {
            // Never more than the key: the old row is not what was checked.
            return $this->filter($entry->hasKey() ? $entry->rowKey : [], $publication);
        }

        return $this->filter($entry->oldRecord, $publication);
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
