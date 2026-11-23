<?php

declare(strict_types=1);

namespace App\Services\Tokens;

use App\Http\Middleware\EnforceAccessToken;
use App\Models\AccessToken;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Http\Request;

/**
 * Resolves the user of a `Bearer sl_pat_…` request: the owner of the token that
 * EnforceAccessToken validated (not revoked, not expired, owner not blocked,
 * address allowed, scope granted) and left on the request. Without that
 * attribute it never authenticates anybody, so a token cannot reach a route
 * the middleware did not see.
 */
class AccessTokenGuard
{
    public function __construct(private readonly UserProvider $provider) {}

    public function __invoke(Request $request): ?Authenticatable
    {
        $token = $request->attributes->get(EnforceAccessToken::ATTRIBUTE);

        if (! $token instanceof AccessToken || ! $token->isActive()) {
            return null;
        }

        $request->attributes->set('auth.access_token', $token->id);

        return $this->provider->retrieveById($token->user_id);
    }
}
