<?php

declare(strict_types=1);

namespace App\Services\ThirdPartyAuth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * The claims PostgreSQL receives (`request.jwt.claims`, read by auth.jwt())
 * for a third-party caller. The claims of the token are passed on, so a row
 * policy can use them like on Supabase, but everything the policies of the
 * application trust is set here and never read from the token:
 *
 * - `role` is always `authenticated` (config rls.roles.authenticated);
 * - `email` is only published when the token says `email_verified: true`;
 * - `sub` is `{issuer id}:{subject}`: never a number, so auth.uid() is null
 *   and a numeric subject of the issuer cannot pass for an account;
 * - `app_metadata` is rebuilt: `roles` holds only the roles the issuer is
 *   allowed to give (never an administrator one), `permissions` is empty;
 * - `aal` is `aal1`, there is no `session_id`, and `topics` (the realtime
 *   topics a token of this application grants) is never passed on.
 *
 * The untouched claims of the token are also under `third_party.claims`.
 */
class ThirdPartyClaims
{
    /** Claims of the token that never reach the top level of the published claims. */
    private const RESERVED = [
        'role', 'sub', 'email', 'aal', 'session_id', 'is_anonymous', 'app_metadata', 'user_metadata', 'third_party', 'iat',
        // Read at the top level by a policy of the application (the realtime
        // topics a Phoenix token grants): never taken from another issuer.
        'topics',
    ];

    public function __construct(private readonly ThirdPartyTokens $tokens) {}

    /**
     * Extension of the claims provider (DefaultClaimsProvider::extend): the
     * claims of an account are left as they are.
     *
     * @param  array<string, mixed>  $claims
     * @return array<string, mixed>
     */
    public function __invoke(array $claims, ?Authenticatable $user, ?Request $request): array
    {
        if (! $user instanceof ThirdPartyUser) {
            return $claims;
        }

        $issuer = $user->issuer();
        $token = $user->tokenClaims();

        return [
            'role' => (string) config('rls.roles.authenticated', 'authenticated'),
            'sub' => $user->getAuthIdentifier(),
            'email' => ($token['email_verified'] ?? null) === true ? $user->getAttribute('email') : null,
            'aal' => 'aal1',
            'is_anonymous' => false,
            'iat' => $claims['iat'] ?? time(),
            'app_metadata' => [
                'provider' => 'third_party',
                'issuer' => $issuer->issuer,
                'issuer_id' => $issuer->id,
                'roles' => $this->tokens->roles($user),
                'permissions' => [],
            ],
            'user_metadata' => [],
            'third_party' => ['sub' => $user->subject(), 'claims' => $token],
        ] + array_diff_key($token, array_flip(self::RESERVED));
    }
}
