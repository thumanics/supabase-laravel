<?php

namespace SupabaseLaravel\Rest\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * Column names of a model's table, read once per process (the Data API's
 * "schema cache"; restart workers after a migration).
 */
class SchemaInspector
{
    /** @var array<string, list<string>> */
    private array $columns = [];

    /**
     * @return list<string>
     */
    public function columns(Model $model): array
    {
        $connection = $model->getConnection();
        $key = $connection->getName().'.'.$model->getTable();

        return $this->columns[$key] ??= array_values($connection->getSchemaBuilder()->getColumnListing($model->getTable()));
    }

    public function hasColumn(Model $model, string $column): bool
    {
        return in_array($column, $this->columns($model), true);
    }
}
