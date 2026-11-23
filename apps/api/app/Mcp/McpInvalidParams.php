<?php

declare(strict_types=1);

namespace App\Mcp;

use RuntimeException;

/**
 * Arguments that do not match the tool's schema: JSON-RPC error -32602.
 */
final class McpInvalidParams extends RuntimeException {}
