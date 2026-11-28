<?php

namespace SupabaseLaravel\Auth\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Support\UserRepresentation;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `auth.reauth[:minutes[,anonymous]]`: a sensitive action needs a
 * password or second factor proven recently (login, MFA verification or
 * POST /auth/v1/reauthenticate within the window). A personal access token
 * never qualifies: it always gets 403 `reauth_required`.
 *
 * `anonymous` (`auth.reauth:,anonymous`): an anonymous user passes with its
 * session, as in PUT /auth/v1/user. It has nothing to prove again (no
 * password, no factor): its session is its only credential, and the action
 * is how it becomes a permanent account.
 */
class EnsureRecentAuthentication
{
    public function __construct(private readonly SessionManager $sessions) {}

    public function handle(Request $request, Closure $next, ?string $minutes = null, ?string $anonymous = null): Response
    {
        if ($request->attributes->get(SessionManager::ATTRIBUTE_ACCESS_TOKEN) !== null) {
            return response()->json([
                'message' => "Action non disponible avec un jeton d'accès.",
                'error' => 'reauth_required',
                'reauthentication_required' => true,
            ], 403);
        }

        $window = $minutes !== null && $minutes !== '' ? (int) $minutes : (int) config('supabase-auth.reauth.window_minutes', 5);
        $session = $this->sessions->current($request);
        $user = $request->user();

        if ($anonymous === 'anonymous' && $session !== null && $user instanceof Authenticatable && UserRepresentation::isAnonymous($user)) {
            return $next($request);
        }

        if ($session !== null && $session->lastAuthenticatedAt()->gt(now()->subMinutes($window))) {
            return $next($request);
        }

        return response()->json([
            'message' => __('auth.unauthorized'),
            'reauthentication_required' => true,
            'window_minutes' => $window,
        ], 403);
    }
}
