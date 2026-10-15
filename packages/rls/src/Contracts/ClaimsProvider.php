<?php

namespace SupabaseLaravel\Rls\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * Builds the JWT-like claims published to PostgreSQL as `request.jwt.claims`.
 *
 * Contract shared with the auth package: the request may carry the attributes
 * `auth.session_id` (string) and `auth.aal` ('aal1'|'aal2'); the provider reads
 * them when present. Claims follow the Supabase layout: `sub`, `role`, `email`,
 * `session_id`, `aal`, `app_metadata.roles`, `app_metadata.permissions`.
 */
interface ClaimsProvider
{
    /**
     * Claims for an authenticated user (role `authenticated`).
     *
     * @return array<string, mixed>
     */
    public function forUser(Authenticatable $user, ?Request $request = null): array;

    /**
     * Claims for an unauthenticated request (role `anon`).
     *
     * @return array<string, mixed>
     */
    public function forAnonymous(?Request $request = null): array;

    /**
     * Claims for server-side work (role `service_role`).
     *
     * @return array<string, mixed>
     */
    public function forService(): array;
}
