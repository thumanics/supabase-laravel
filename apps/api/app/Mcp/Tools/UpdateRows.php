<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Arguments;
use App\Mcp\McpContext;
use App\Mcp\McpInvalidParams;
use App\Services\Tokens\AccessTokenScopes;

class UpdateRows extends DataTool
{
    public function name(): string
    {
        return 'update_rows';
    }

    public function description(): string
    {
        return 'Update the rows of a table that match the filters (at least one filter is required), as the owner of the token. Returns the updated rows.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'table' => ['type' => 'string'],
                'values' => ['type' => 'object', 'description' => 'Columns to set.'],
                'filters' => self::filtersSchema('Which rows to update (required, at least one).'),
            ],
            'required' => ['table', 'values', 'filters'],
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
        $values = $arguments['values'] ?? null;

        if (! is_array($values) || $values === [] || array_is_list($values)) {
            throw new McpInvalidParams('"values" must be a non-empty object.');
        }

        $result = $this->api->call($context, 'PATCH', $this->url($table, Arguments::queryString($filters)), $values, ['Prefer' => 'return=representation']);

        return ['rows' => $result['rows'] ?? [], 'count' => count($result['rows'] ?? [])];
    }
}
