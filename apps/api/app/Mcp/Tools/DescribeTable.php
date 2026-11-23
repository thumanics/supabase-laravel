<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Arguments;
use App\Mcp\McpContext;
use App\Mcp\McpTool;
use App\Mcp\McpToolError;
use App\Services\Tokens\AccessTokenScopes;
use SupabaseLaravel\Rest\Schema\Column;
use SupabaseLaravel\Rest\Schema\ExposedSchema;

class DescribeTable extends McpTool
{
    public function __construct(private readonly ExposedSchema $schema) {}

    public function name(): string
    {
        return 'describe_table';
    }

    public function description(): string
    {
        return 'Describe the columns of a table (type, nullability, primary key, readable / writable / filterable / sortable through the Data API).';
    }

    public function schema(): array
    {
        return ['type' => 'object', 'properties' => ['table' => ['type' => 'string']], 'required' => ['table']];
    }

    public function scopes(): array
    {
        return [AccessTokenScopes::REST_READ];
    }

    public function call(array $arguments, McpContext $context): array
    {
        $name = Arguments::identifier($arguments, 'table');

        foreach (ListTables::visible($this->schema, $context) as $table) {
            if ($table->name !== $name) {
                continue;
            }

            return [
                'table' => $table->name,
                'primary_key' => array_diff($table->primaryKey(), $table->readable) === [] ? $table->primaryKey() : [],
                'columns' => array_map(static fn (Column $column): array => [
                    'name' => $column->name,
                    'type' => $column->dataType === 'USER-DEFINED' ? $column->udtName : $column->dataType,
                    'nullable' => $column->nullable,
                    'has_default' => $column->hasDefault,
                    'primary_key' => $column->primaryKey,
                    'enum_values' => $column->enumValues,
                    'readable' => in_array($column->name, $table->readable, true),
                    'writable' => in_array($column->name, $table->writable, true),
                    'filterable' => in_array($column->name, $table->filterable, true),
                    'sortable' => in_array($column->name, $table->sortable, true),
                ], $table->rowColumns()),
            ];
        }

        throw new McpToolError('Table not found.', 'table_not_found');
    }
}
