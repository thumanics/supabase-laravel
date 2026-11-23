<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Arguments;
use App\Mcp\McpContext;
use App\Mcp\McpInvalidParams;
use App\Services\Tokens\AccessTokenScopes;

class InsertRows extends DataTool
{
    public function name(): string
    {
        return 'insert_rows';
    }

    public function description(): string
    {
        return 'Insert one or more rows into a table through the Data API, as the owner of the token. Returns the created rows.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'table' => ['type' => 'string'],
                'rows' => ['type' => 'array', 'minItems' => 1, 'maxItems' => (int) config('mcp.max_insert_rows', 100), 'items' => ['type' => 'object']],
            ],
            'required' => ['table', 'rows'],
        ];
    }

    public function scopes(): array
    {
        return [AccessTokenScopes::REST_WRITE];
    }

    public function writes(): bool
    {
        return true;
    }

    public function call(array $arguments, McpContext $context): array
    {
        $table = Arguments::identifier($arguments, 'table');
        $rows = $arguments['rows'] ?? null;
        $max = (int) config('mcp.max_insert_rows', 100);

        if (! is_array($rows) || ! array_is_list($rows) || $rows === [] || count($rows) > $max) {
            throw new McpInvalidParams("\"rows\" must be a list of 1 to {$max} objects.");
        }
        foreach ($rows as $row) {
            if (! is_array($row) || $row === [] || array_is_list($row)) {
                throw new McpInvalidParams('Each row must be a non-empty object.');
            }
        }

        $result = $this->api->call($context, 'POST', $this->url($table), $rows, ['Prefer' => 'return=representation']);

        return ['rows' => $result['rows'] ?? [], 'count' => count($result['rows'] ?? [])];
    }
}
