<?php

declare(strict_types=1);

namespace App\Mcp;

use RuntimeException;

/**
 * A tool that ran and failed for a reason the caller may read (refused, not
 * found, rejected by the Data API): reported as a tool result with isError.
 */
final class McpToolError extends RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode = 'tool_error')
    {
        parent::__construct($message);
    }
}
