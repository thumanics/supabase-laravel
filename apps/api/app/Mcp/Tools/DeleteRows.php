<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Arguments;
use App\Mcp\McpContext;
use App\Services\Tokens\AccessTokenScopes;

class DeleteRows extends DataTool
{
    public function name(): string
    {
        return 'delete_rows';
    }

    public function description(): string
    {
        return 'Delete the rows of a table that match the filters (at least one filter is required), as the owner of the token. Returns the deleted rows.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'table' => ['type' => 'string'],
                'filters' => self::filtersSchema('Which rows to delete (required, at least one).'),
            ],
            'required' => ['table', 'filters'],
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
        $filters = Arguments::filters($arguments, true);

        $result = $this->api->call($context, 'DELETE', $this->url($table, Arguments::queryString($filters)), null, ['Prefer' => 'return=representation']);

        return ['rows' => $result['rows'] ?? [], 'count' => count($result['rows'] ?? [])];
    }
}
