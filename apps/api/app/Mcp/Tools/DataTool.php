<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\InternalApi;
use App\Mcp\McpTool;

/**
 * Base of the tools that go through the Data API (/rest/v1) as the owner.
 */
abstract class DataTool extends McpTool
{
    public function __construct(protected readonly InternalApi $api) {}

    protected function url(string $table, string $queryString = ''): string
    {
        return '/'.trim((string) config('rest.prefix', 'rest/v1'), '/').'/'.$table.($queryString === '' ? '' : '?'.$queryString);
    }

    /**
     * @return array<string, mixed>
     */
    protected static function filtersSchema(string $description): array
    {
        return [
            'type' => 'array',
            'description' => $description,
            'maxItems' => 20,
            'items' => [
                'type' => 'object',
                'properties' => [
                    'column' => ['type' => 'string'],
                    'op' => ['type' => 'string', 'enum' => ['eq', 'neq', 'lt', 'gt', 'like', 'in'], 'default' => 'eq'],
                    'value' => ['description' => 'A string, number or boolean; a list for "in". For "like", use * as the wildcard.'],
                ],
                'required' => ['column', 'value'],
            ],
        ];
    }
}
