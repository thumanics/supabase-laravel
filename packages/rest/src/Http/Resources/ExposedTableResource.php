<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use SupabaseLaravel\Rest\Schema\Column;
use SupabaseLaravel\Rest\Schema\ExposedTable;

/**
 * An exposed table for the Studio's table editor: its readable columns
 * (the model's hidden attributes never appear, exactly as in a row) with
 * what the Data API lets the caller do with each of them.
 *
 * @mixin ExposedTable
 */
class ExposedTableResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var ExposedTable $table */
        $table = $this->resource;

        return [
            'name' => $table->name,
            'table' => $table->table,
            'public' => $table->public,
            'primary_key' => $this->readablePrimaryKey($table),
            'columns' => array_map(fn (Column $column): array => $this->column($table, $column), $table->rowColumns()),
        ];
    }

    /**
     * The key the editor targets a row with. A key column the rows do not
     * carry (hidden attribute) cannot be matched: the table is then keyless
     * for the Studio (read-only grid) rather than half-addressable.
     *
     * @return list<string>
     */
    private function readablePrimaryKey(ExposedTable $table): array
    {
        $key = $table->primaryKey();

        return array_diff($key, $table->readable) === [] ? $key : [];
    }

    /**
     * @return array<string, mixed>
     */
    private function column(ExposedTable $table, Column $column): array
    {
        return [
            'name' => $column->name,
            'type' => $column->baseType(),
            'data_type' => $column->dataType,
            'array' => $column->isArray(),
            'nullable' => $column->nullable,
            'default' => $column->default,
            'generated' => $column->generated,
            'max_length' => $column->maxLength,
            'enum_values' => $column->enumValues,
            'primary_key' => $column->primaryKey,
            'writable' => in_array($column->name, $table->writable, true),
            'upsert_only' => $table->isUpsertOnly($column),
            'filterable' => in_array($column->name, $table->filterable, true),
            'sortable' => in_array($column->name, $table->sortable, true),
        ];
    }
}
