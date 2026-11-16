<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Schema;

use SupabaseLaravel\Rest\Schema\Column;
use SupabaseLaravel\Rest\Schema\ExposedTable;

/**
 * One exposed table while the schema is generated: its Data API
 * description, the GraphQL names derived from it and where it lives.
 */
final class TableEntry
{
    /**
     * @param  string  $type  GraphQL object type (`Categories`)
     * @param  string  $field  prefix of the root fields (`categories` in `categoriesCollection`)
     * @param  string  $location  connection name and database table, to match foreign keys
     */
    public function __construct(
        public readonly ExposedTable $table,
        public readonly string $type,
        public readonly string $field,
        public readonly string $connection,
        public readonly string $location,
    ) {}

    /**
     * Readable columns whose name is a valid GraphQL field name.
     *
     * @return list<Column>
     */
    public function rowColumns(): array
    {
        return self::named($this->table->rowColumns());
    }

    /**
     * Columns an insert or an update may set: mass-assignable and not
     * generated. A primary key outside `$fillable` is only read by the Data
     * API's upserts, which GraphQL does not offer.
     *
     * @return list<Column>
     */
    public function writableColumns(): array
    {
        return array_values(array_filter(
            self::named($this->table->writableColumns()),
            fn (Column $column): bool => ! $column->generated && ! $this->table->isUpsertOnly($column),
        ));
    }

    /**
     * @return list<Column>
     */
    public function filterableColumns(): array
    {
        return array_values(array_filter(
            self::named($this->table->filterableColumns()),
            fn (Column $column): bool => ! in_array($column->name, ['and', 'or', 'not'], true),
        ));
    }

    /**
     * @return list<Column>
     */
    public function sortableColumns(): array
    {
        return array_values(array_filter(
            self::named($this->table->columns),
            fn (Column $column): bool => in_array($column->name, $this->table->sortable, true),
        ));
    }

    /**
     * The primary key when it is one filterable column, null otherwise.
     */
    public function primaryKey(): ?Column
    {
        $primaryKey = $this->table->primaryKey();
        if (count($primaryKey) !== 1) {
            return null;
        }

        foreach ($this->filterableColumns() as $column) {
            if ($column->name === $primaryKey[0]) {
                return $column;
            }
        }

        return null;
    }

    public function isFilterable(string $column): bool
    {
        return in_array($column, $this->table->filterable, true);
    }

    public static function isName(string $name): bool
    {
        return preg_match('/^(?!__)[_A-Za-z][_0-9A-Za-z]*$/', $name) === 1;
    }

    /**
     * @param  list<Column>  $columns
     * @return list<Column>
     */
    private static function named(array $columns): array
    {
        return array_values(array_filter($columns, fn (Column $column): bool => self::isName($column->name)));
    }
}
