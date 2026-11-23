<?php

namespace SupabaseLaravel\Rest\Support;

use Illuminate\Database\Eloquent\Model;
use SupabaseLaravel\Rest\Schema\VectorColumn;

/**
 * Column names of a model's table, read once per process (the Data API's
 * "schema cache"; restart workers after a migration).
 */
class SchemaInspector
{
    /** @var array<string, list<string>> */
    private array $columns = [];

    /** @var array<string, array<string, VectorColumn>> */
    private array $vectorColumns = [];

    /**
     * Forgets everything read so far (another database is about to be served,
     * see App\Projects\ProjectContext).
     */
    public function flush(): void
    {
        $this->columns = [];
        $this->vectorColumns = [];
    }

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

    /**
     * The pgvector columns of the table, by name (none on other drivers or
     * without the extension).
     *
     * @return array<string, VectorColumn>
     */
    public function vectorColumns(Model $model): array
    {
        $connection = $model->getConnection();
        $key = $connection->getName().'.'.$model->getTable();

        if (isset($this->vectorColumns[$key])) {
            return $this->vectorColumns[$key];
        }

        if ($connection->getDriverName() !== 'pgsql') {
            return $this->vectorColumns[$key] = [];
        }

        $rows = $connection->select(<<<'SQL'
            select a.attname as name, pg_catalog.format_type(a.atttypid, a.atttypmod) as type
            from pg_catalog.pg_attribute a
            join pg_catalog.pg_class c on c.oid = a.attrelid
            join pg_catalog.pg_namespace n on n.oid = c.relnamespace
            join pg_catalog.pg_type t on t.oid = a.atttypid
            where n.nspname = current_schema() and c.relname = ? and a.attnum > 0 and not a.attisdropped and t.typname = 'vector'
            order by a.attnum
            SQL, [$model->getTable()]);

        $columns = [];
        foreach ($rows as $row) {
            $name = (string) $row->name;
            $dimensions = preg_match('/\((\d+)\)/', (string) $row->type, $match) === 1 ? (int) $match[1] : null;
            $columns[$name] = new VectorColumn($name, $dimensions);
        }

        return $this->vectorColumns[$key] = $columns;
    }
}
