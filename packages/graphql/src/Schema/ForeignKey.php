<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Schema;

/**
 * A single-column foreign key: `table.column` references
 * `foreignTable.foreignColumn`. Table names are schema-qualified outside
 * the connection's current schema, like a model's `$table`.
 */
final class ForeignKey
{
    public function __construct(
        public readonly string $table,
        public readonly string $column,
        public readonly string $foreignTable,
        public readonly string $foreignColumn,
    ) {}
}
