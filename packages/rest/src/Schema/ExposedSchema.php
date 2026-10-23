<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Schema;

use Closure;
use Illuminate\Database\Eloquent\Model;
use SupabaseLaravel\Rest\Orion\GatewayFactory;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;

/**
 * The exposed tables as the Data API serves them: the registry says which
 * tables exist, information_schema gives their columns, and the Orion
 * controller and Eloquent model of each table say what may be read,
 * written, filtered and sorted. Tables not registered in `rest.resources`
 * never appear.
 */
class ExposedSchema
{
    public function __construct(
        private readonly ResourceRegistry $registry,
        private readonly GatewayFactory $gateways,
        private readonly DatabaseSchema $database,
    ) {}

    /**
     * Every exposed table, sorted by name (the CLI's view: PostgREST's
     * `openapi-mode = ignore-privileges`).
     *
     * @param  (Closure(OrionGateway): bool)|null  $include
     * @return list<ExposedTable>
     */
    public function tables(?Closure $include = null): array
    {
        $tables = [];
        foreach ($this->registry->all() as $definition) {
            $gateway = $this->gateways->make($definition);
            if ($include !== null && ! $include($gateway)) {
                continue;
            }

            $table = $this->describe($gateway);
            if ($table !== null) {
                $tables[$table->name] = $table;
            }
        }
        ksort($tables, SORT_STRING);

        return array_values($tables);
    }

    /**
     * The tables the current caller may list (PostgREST's
     * `openapi-mode = follow-privileges`): an anonymous caller only sees
     * tables marked `public`, and every caller only the tables whose policy
     * grants it `viewAny`, the ability a listing needs.
     *
     * @return list<ExposedTable>
     */
    public function visibleTables(bool $authenticated): array
    {
        return $this->tables(fn (OrionGateway $gateway): bool => ($authenticated || $gateway->definition->public)
            && $gateway->allows('index', get_class($gateway->model())));
    }

    private function describe(OrionGateway $gateway): ?ExposedTable
    {
        $model = $gateway->model();
        $columns = $this->database->columns($model->getConnection(), $model->getTable());
        if ($columns === []) {
            return null;
        }

        $names = array_map(fn (Column $column): string => $column->name, $columns);
        $primaryKey = array_values(array_filter($names, fn (string $name): bool => $name === $model->getKeyName()));

        return new ExposedTable(
            name: $gateway->table(),
            table: $model->getTable(),
            public: $gateway->definition->public,
            columns: $columns,
            readable: array_values(array_filter($names, fn (string $name): bool => $this->isReadable($model, $name))),
            writable: array_values(array_filter($names, fn (string $name): bool => $model->isFillable($name) || in_array($name, $primaryKey, true))),
            filterable: array_values(array_filter($names, fn (string $name): bool => $gateway->isFilterable($name))),
            sortable: array_values(array_filter($names, fn (string $name): bool => $gateway->isSortable($name))),
            upsertOnly: array_values(array_filter($primaryKey, fn (string $name): bool => ! $model->isFillable($name))),
        );
    }

    /**
     * Same rule as Model::toArray(): `$visible` wins when set, `$hidden`
     * removes. Rows go through the API resource, built from the model.
     */
    private function isReadable(Model $model, string $column): bool
    {
        $visible = $model->getVisible();
        if ($visible !== [] && ! in_array($column, $visible, true)) {
            return false;
        }

        return ! in_array($column, $model->getHidden(), true);
    }
}
