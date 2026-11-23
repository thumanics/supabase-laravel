<?php

declare(strict_types=1);

namespace App\Services\ThirdPartyAuth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use SupabaseLaravel\Rls\Claims\DefaultClaimsProvider;

/**
 * The claims provider of the application (config rls.claims.provider): the
 * one of the rls package for an account, and for the bearer of a
 * third-party token the claims ThirdPartyClaims builds. It runs after the
 * registered extensions, so none of them can add a role to such a caller.
 */
class PlatformClaimsProvider extends DefaultClaimsProvider
{
    public function forUser(Authenticatable $user, ?Request $request = null): array
    {
        $claims = parent::forUser($user, $request);

        return $user instanceof ThirdPartyUser ? app(ThirdPartyClaims::class)($claims, $user, $request) : $claims;
    }
}
