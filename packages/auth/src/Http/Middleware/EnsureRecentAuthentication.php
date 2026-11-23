<?php

namespace SupabaseLaravel\Auth\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Services\SessionManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `auth.reauth[:minutes]`: a sensitive action needs a password or
 * second factor proven recently (login, MFA verification or
 * POST /auth/v1/reauthenticate within the window). A personal access token
 * never qualifies: it always gets 403 `reauth_required`.
 */
class EnsureRecentAuthentication
{
    public function __construct(private readonly SessionManager $sessions) {}

    public function handle(Request $request, Closure $next, ?string $minutes = null): Response
    {
        if ($request->attributes->get(SessionManager::ATTRIBUTE_ACCESS_TOKEN) !== null) {
            return response()->json([
                'message' => "Action non disponible avec un jeton d'accès.",
                'error' => 'reauth_required',
                'reauthentication_required' => true,
            ], 403);
        }

        $window = $minutes !== null ? (int) $minutes : (int) config('supabase-auth.reauth.window_minutes', 5);
        $session = $this->sessions->current($request);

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
