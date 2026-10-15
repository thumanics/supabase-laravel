<?php

namespace SupabaseLaravel\Auth\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Services\SessionManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `auth.reauth[:minutes]`: a sensitive action needs a password or
 * second factor proven recently (login, MFA verification or
 * POST /auth/v1/reauthenticate within the window).
 */
class EnsureRecentAuthentication
{
    public function __construct(private readonly SessionManager $sessions) {}

    public function handle(Request $request, Closure $next, ?string $minutes = null): Response
    {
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
