<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Models\AccessToken;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * Who calls the MCP endpoint: the validated personal access token and its owner.
 */
final class McpContext
{
    public function __construct(
        public readonly Request $request,
        public readonly AccessToken $token,
        public readonly User $owner,
    ) {}

    /**
     * @return list<string>|null the tables the token is restricted to
     */
    public function tables(): ?array
    {
        return $this->token->tables !== null && $this->token->tables !== [] ? $this->token->tables : null;
    }

    /**
     * @return list<string>|null the buckets the token is restricted to
     */
    public function buckets(): ?array
    {
        return $this->token->buckets !== null && $this->token->buckets !== [] ? $this->token->buckets : null;
    }
}
