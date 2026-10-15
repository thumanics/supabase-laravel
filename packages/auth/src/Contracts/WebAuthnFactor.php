<?php

namespace SupabaseLaravel\Auth\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Extension point for passkeys: bind an implementation (e.g. built on
 * web-auth/webauthn-lib) and enable `supabase-auth.webauthn.enabled`.
 */
interface WebAuthnFactor
{
    /**
     * Start a registration ceremony: returns the PublicKeyCredentialCreationOptions.
     *
     * @return array<string, mixed>
     */
    public function enroll(Authenticatable $user, ?string $friendlyName = null): array;

    /**
     * Start an assertion ceremony: returns the PublicKeyCredentialRequestOptions.
     *
     * @return array<string, mixed>
     */
    public function challenge(Authenticatable $user): array;

    /**
     * Validate a registration or assertion response.
     *
     * @param  array<string, mixed>  $response
     */
    public function verify(Authenticatable $user, array $response): bool;
}
