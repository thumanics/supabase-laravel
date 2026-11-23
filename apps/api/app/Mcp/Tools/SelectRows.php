<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Arguments;
use App\Mcp\McpContext;
use App\Services\Tokens\AccessTokenScopes;

class SelectRows extends DataTool
{
    public function name(): string
    {
        return 'select_rows';
    }

    public function description(): string
    {
        return 'Read rows of a table through the Data API, as the owner of the token (row level security applies).';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'table' => ['type' => 'string'],
                'columns' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => 'Columns to return (default: all).'],
                'filters' => self::filtersSchema('Conditions, all of which must hold.'),
                'order' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['column' => ['type' => 'string'], 'direction' => ['type' => 'string', 'enum' => ['asc', 'desc']]], 'required' => ['column']]],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 100],
            ],
            'required' => ['table'],
        ];
    }

    public function scopes(): array
    {
        return [AccessTokenScopes::REST_READ];
    }

    public function call(array $arguments, McpContext $context): array
    {
        $table = Arguments::identifier($arguments, 'table');
        $columns = Arguments::columns($arguments);
        $order = Arguments::order($arguments);
        $max = min(1000, (int) config('mcp.max_rows', 1000));
        $limit = Arguments::integer($arguments, 'limit', min(100, $max), 1, $max);

        $extra = ['select' => $columns === [] ? '*' : implode(',', $columns), 'limit' => (string) $limit];
        if ($order !== []) {
            $extra['order'] = implode(',', $order);
        }

        $result = $this->api->call($context, 'GET', $this->url($table, Arguments::queryString(Arguments::filters($arguments, false), $extra)));
        $rows = $result['rows'] ?? [];

        return ['rows' => $rows, 'count' => count($rows)];
    }
}
