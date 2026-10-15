<?php

namespace SupabaseLaravel\Rls;

/**
 * Role + claims currently applied to the database connection.
 */
final class RlsContext
{
    /**
     * @param  array<string, mixed>  $claims
     */
    public function __construct(
        public readonly string $role,
        public readonly array $claims,
    ) {}

    public function sub(): ?string
    {
        $sub = $this->claims['sub'] ?? null;

        return $sub === null ? null : (string) $sub;
    }

    public function claimsJson(): string
    {
        return json_encode($this->claims, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
