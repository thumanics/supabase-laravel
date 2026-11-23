<?php

declare(strict_types=1);

namespace App\Mcp;

/**
 * One MCP tool. A tool is offered, and callable, only when the token holds
 * every scope it lists and, for an administrator tool, when its owner is an
 * administrator. Tools never build SQL: they go through the Data API, the
 * storage service or the studio services, as the owner of the token.
 */
abstract class McpTool
{
    abstract public function name(): string;

    abstract public function description(): string;

    /**
     * @return array<string, mixed> JSON schema of the arguments
     */
    abstract public function schema(): array;

    /**
     * @return list<string> scopes the token must hold, on top of `mcp`
     */
    abstract public function scopes(): array;

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed> the data handed back to the assistant
     */
    abstract public function call(array $arguments, McpContext $context): array;

    public function writes(): bool
    {
        return false;
    }

    public function adminOnly(): bool
    {
        return false;
    }

    /**
     * The first reason the caller may not use this tool, or null.
     */
    public function denial(McpContext $context): ?string
    {
        foreach ($this->scopes() as $scope) {
            if (! $context->token->can($scope)) {
                return __('mcp.scope_missing', ['scope' => $scope]);
            }
        }

        if ($this->adminOnly() && ! $context->owner->hasRole('admin')) {
            return __('mcp.admin_required');
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => $this->name(),
            'description' => $this->description(),
            'inputSchema' => $this->schema(),
            'annotations' => [
                'readOnlyHint' => ! $this->writes(),
                'destructiveHint' => $this->writes(),
                'openWorldHint' => false,
            ],
        ];
    }
}
