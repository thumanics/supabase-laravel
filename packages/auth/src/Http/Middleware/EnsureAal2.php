<?php

namespace SupabaseLaravel\Auth\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Services\SessionManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `auth.aal2`: the session must have verified a second factor.
 */
class EnsureAal2
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->attributes->get(SessionManager::ATTRIBUTE_AAL) === AuthSession::AAL2) {
            return $next($request);
        }

        return response()->json([
            'message' => __('auth.otp_required'),
            'otp_required' => true,
            'aal_required' => AuthSession::AAL2,
        ], 403);
    }
}
