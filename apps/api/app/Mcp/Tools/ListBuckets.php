<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\InternalApi;
use App\Mcp\McpContext;
use App\Mcp\McpTool;
use App\Mcp\McpToolError;
use App\Services\Tokens\AccessTokenScopes;

class ListBuckets extends McpTool
{
    public function __construct(private readonly InternalApi $api) {}

    public function name(): string
    {
        return 'list_buckets';
    }

    public function description(): string
    {
        return 'List the storage buckets the owner of the token may see.';
    }

    public function schema(): array
    {
        return ['type' => 'object', 'properties' => new \stdClass];
    }

    public function scopes(): array
    {
        return [AccessTokenScopes::STORAGE_READ];
    }

    public function call(array $arguments, McpContext $context): array
    {
        $prefix = '/'.trim((string) config('supabase-storage.routes.prefix', 'storage/v1'), '/');
        $allowed = $context->buckets();

        if ($allowed === null) {
            return ['buckets' => $this->api->call($context, 'GET', $prefix.'/bucket')['rows'] ?? []];
        }

        // A token restricted to buckets cannot list them all: ask for each of its own.
        $buckets = [];
        foreach ($allowed as $name) {
            try {
                $buckets[] = $this->api->call($context, 'GET', $prefix.'/bucket/'.rawurlencode($name));
            } catch (McpToolError) {
                continue;
            }
        }

        return ['buckets' => $buckets];
    }
}
