<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Outbox;

use InvalidArgumentException;
use stdClass;

/**
 * One captured change, as the trigger wrote it.
 */
final class OutboxEntry
{
    public const OPERATIONS = ['INSERT', 'UPDATE', 'DELETE'];

    /**
     * @param  'INSERT'|'UPDATE'|'DELETE'  $operation
     * @param  array<string, mixed>  $rowKey  primary key of the row (empty when the table has none)
     * @param  array<string, mixed>|null  $record  new row (insert / update), minus the hidden columns
     * @param  array<string, mixed>|null  $oldRecord  old row: primary key only, or the full row (minus hidden) with REPLICA IDENTITY FULL; the payload keeps the key only for a row-level table
     * @param  string  $createdAt  instant the trigger ran, in the writer's transaction (clock_timestamp()), not the commit
     */
    public function __construct(
        public readonly int $id,
        public readonly string $schema,
        public readonly string $table,
        public readonly string $operation,
        public readonly array $rowKey,
        public readonly ?array $record,
        public readonly ?array $oldRecord,
        public readonly string $createdAt,
        public readonly int $attempts = 0,
    ) {}

    public static function fromRow(stdClass $row): self
    {
        $operation = (string) $row->operation;

        if (! in_array($operation, self::OPERATIONS, true)) {
            throw new InvalidArgumentException("Outbox entry {$row->id}: unknown operation [{$operation}].");
        }

        /** @var 'INSERT'|'UPDATE'|'DELETE' $operation */
        return new self(
            (int) $row->id,
            (string) $row->table_schema,
            (string) $row->table_name,
            $operation,
            self::json($row->row_key) ?? [],
            self::json($row->record),
            self::json($row->old_record),
            (string) $row->created_at,
            (int) ($row->attempts ?? 0),
        );
    }

    public function hasKey(): bool
    {
        return $this->rowKey !== [];
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function json(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        if (is_array($value)) {
            /** @var array<string, mixed> $value */
            return $value;
        }

        $decoded = json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR);

        /** @var array<string, mixed> */
        return is_array($decoded) ? $decoded : [];
    }
}
