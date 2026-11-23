<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\McpContext;
use App\Mcp\McpTool;
use App\Services\Tokens\AccessTokenScopes;
use SupabaseLaravel\Rest\Schema\ExposedSchema;
use SupabaseLaravel\Rest\Schema\ExposedTable;

class ListTables extends McpTool
{
    public function __construct(private readonly ExposedSchema $schema) {}

    public function name(): string
    {
        return 'list_tables';
    }

    public function description(): string
    {
        return 'List the tables of the public schema exposed by the Data API that the owner of the token may list.';
    }

    public function schema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass];
    }

    public function scopes(): array
    {
        return [AccessTokenScopes::REST_READ];
    }

    public function call(array $arguments, McpContext $context): array
    {
        return ['tables' => array_map(
            static fn (ExposedTable $table): array => ['name' => $table->name, 'columns' => count($table->readable), 'primary_key' => $table->primaryKey()],
            self::visible($this->schema, $context),
        )];
    }

    /**
     * @return list<ExposedTable>
     */
    public static function visible(ExposedSchema $schema, McpContext $context): array
    {
        $allowed = $context->tables();

        return array_values(array_filter(
            $schema->visibleTables(true),
            static fn (ExposedTable $table): bool => $allowed === null || in_array($table->name, $allowed, true),
        ));
    }
}
