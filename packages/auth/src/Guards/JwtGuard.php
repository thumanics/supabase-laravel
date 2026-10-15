<?php

namespace SupabaseLaravel\Auth\Guards;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Services\Jwt;
use SupabaseLaravel\Auth\Services\SessionManager;

/**
 * Resolves the user of a `Bearer <ES256 JWT>` request. Registered as the
 * `supabase-jwt` guard driver and added to `sanctum.guard`, so `auth:sanctum`
 * accepts the session cookie, this JWT or a Sanctum personal token.
 *
 * The token is only trusted when its session is still usable: a revoked or
 * expired session (device removed, refresh token reuse...) stops every
 * access token of that session at once.
 */
class JwtGuard
{
    public function __construct(
        private readonly Jwt $jwt,
        private readonly SessionManager $sessions,
        private readonly UserProvider $provider,
    ) {}

    public function __invoke(Request $request): ?Authenticatable
    {
        $token = $request->bearerToken();

        if ($token === null || substr_count($token, '.') !== 2) {
            return null;
        }

        $claims = $this->jwt->decode($token);
        if ($claims === null || ! is_string($claims['session_id'] ?? null)) {
            return null;
        }

        $session = AuthSession::query()->find($claims['session_id']);
        if ($session === null || ! $session->isUsable()) {
            return null;
        }

        $user = $this->provider->retrieveById($session->user_id);
        if ($user === null) {
            return null;
        }

        $this->sessions->bind($request, $session);

        return $user;
    }
}
