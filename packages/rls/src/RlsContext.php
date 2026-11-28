<?php

namespace SupabaseLaravel\Rls;

/**
 * Role + claims currently applied to the database connection, plus the
 * transaction-local settings that come with the role (its timeouts, see
 * `rls.role_timeouts`).
 */
final class RlsContext
{
    /**
     * @param  array<string, mixed>  $claims
     * @param  array<string, string>  $settings  name => value, from SupabaseLaravel\Rls\Support\RoleSettings
     */
    public function __construct(
        public readonly string $role,
        public readonly array $claims,
        public readonly array $settings = [],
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
