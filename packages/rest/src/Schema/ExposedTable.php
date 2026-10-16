<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Schema;

/**
 * A table exposed under /rest/v1, with what the API really does with each
 * of its columns.
 */
final class ExposedTable
{
    /**
     * @param  string  $name  name in the URL (/rest/v1/{name}), key of `rest.resources`
     * @param  string  $table  database table of the model (may be schema-qualified)
     * @param  list<Column>  $columns  every column, in declaration order
     * @param  list<string>  $readable  columns of a returned row (the model's hidden attributes left out)
     * @param  list<string>  $writable  columns an insert/update may set (mass-assignable ones, plus the primary key for upserts)
     * @param  list<string>  $filterable  columns accepted by the row filters
     * @param  list<string>  $sortable  columns accepted by `order=`
     * @param  list<string>  $upsertOnly  writable columns the model does not mass-assign (a primary key outside
     *                                    `$fillable`): an upsert reads them to find the existing row, a plain
     *                                    insert or an update silently drops them (Eloquent's fill())
     */
    public function __construct(
        public readonly string $name,
        public readonly string $table,
        public readonly bool $public,
        public readonly array $columns,
        public readonly array $readable,
        public readonly array $writable,
        public readonly array $filterable,
        public readonly array $sortable,
        public readonly array $upsertOnly = [],
    ) {}

    /**
     * @return list<Column>
     */
    public function rowColumns(): array
    {
        return $this->only($this->readable);
    }

    /**
     * @return list<Column>
     */
    public function writableColumns(): array
    {
        return $this->only($this->writable);
    }

    /**
     * @return list<Column>
     */
    public function filterableColumns(): array
    {
        return $this->only($this->filterable);
    }

    public function isUpsertOnly(Column $column): bool
    {
        return in_array($column->name, $this->upsertOnly, true);
    }

    /**
     * @return list<string>
     */
    public function primaryKey(): array
    {
        return array_values(array_map(
            fn (Column $column): string => $column->name,
            array_filter($this->columns, fn (Column $column): bool => $column->primaryKey),
        ));
    }

    /**
     * @param  list<string>  $names
     * @return list<Column>
     */
    private function only(array $names): array
    {
        return array_values(array_filter($this->columns, fn (Column $column): bool => in_array($column->name, $names, true)));
    }
}
