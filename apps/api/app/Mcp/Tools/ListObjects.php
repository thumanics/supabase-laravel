<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\Arguments;
use App\Mcp\InternalApi;
use App\Mcp\McpContext;
use App\Mcp\McpInvalidParams;
use App\Mcp\McpTool;
use App\Services\Tokens\AccessTokenScopes;

class ListObjects extends McpTool
{
    public function __construct(private readonly InternalApi $api) {}

    public function name(): string
    {
        return 'list_objects';
    }

    public function description(): string
    {
        return 'List the objects and folders of a bucket under a prefix.';
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'bucket' => ['type' => 'string'],
                'prefix' => ['type' => 'string', 'description' => 'Folder to list (default: the root).'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 1000, 'default' => 100],
                'offset' => ['type' => 'integer', 'minimum' => 0],
            ],
            'required' => ['bucket'],
        ];
    }

    public function scopes(): array
    {
        return [AccessTokenScopes::STORAGE_READ];
    }

    public function call(array $arguments, McpContext $context): array
    {
        $bucket = Arguments::bucket($arguments);
        $prefix = $arguments['prefix'] ?? '';
        if (! is_string($prefix) || strlen($prefix) > 1024) {
            throw new McpInvalidParams('"prefix" must be a string of at most 1024 characters.');
        }

        $body = [
            'prefix' => $prefix,
            'limit' => Arguments::integer($arguments, 'limit', 100, 1, 1000),
            'offset' => Arguments::integer($arguments, 'offset', 0, 0, 1_000_000),
        ];

        $base = '/'.trim((string) config('supabase-storage.routes.prefix', 'storage/v1'), '/');
        $result = $this->api->call($context, 'POST', $base.'/object/list/'.rawurlencode($bucket), $body);

        return ['bucket' => $bucket, 'prefix' => $prefix, 'rows' => $result['rows'] ?? []];
    }
}
