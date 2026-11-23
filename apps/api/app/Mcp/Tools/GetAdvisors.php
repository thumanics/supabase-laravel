<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Mcp\McpContext;
use App\Mcp\McpTool;
use App\Services\Studio\Advisor\AdvisorService;
use App\Services\Tokens\AccessTokenScopes;

class GetAdvisors extends McpTool
{
    public function __construct(private readonly AdvisorService $advisor) {}

    public function name(): string
    {
        return 'get_advisors';
    }

    public function description(): string
    {
        return 'Security and performance findings of the database (Studio > Advisor). Administrators only. Suggested fixes are text and are never run.';
    }

    public function schema(): array
    {
        return ['type' => 'object', 'properties' => ['refresh' => ['type' => 'boolean', 'description' => 'Recompute instead of reading the 60 s cache.']]];
    }

    public function scopes(): array
    {
        return [AccessTokenScopes::STUDIO_READ];
    }

    public function adminOnly(): bool
    {
        return true;
    }

    public function call(array $arguments, McpContext $context): array
    {
        return $this->advisor->report(($arguments['refresh'] ?? false) === true);
    }
}
