<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Role gate for already-authenticated requests.
 *
 * The pre-authentication branch that looked the submitted email up and answered
 * 403 when the account existed with another role was removed on 2026-09-04: it let
 * anyone enumerate which addresses are admins (security audit, VULN-016). The
 * role expected at login is now enforced AFTER the credentials are checked, in
 * AuthenticateController::login, with the same response as a wrong password.
 */
class EnsureUserIsAdmin
{
    public function handle(Request $request, Closure $next, ...$requiredRoles): Response
    {
        if (empty($requiredRoles)) {
            $requiredRoles = ['admin'];
        }

        if (Auth::check() && ! Auth::user()->hasAnyRole($requiredRoles)) {
            return response()->json([
                'message' => __('maintenance.unauthorized_user'),
            ], 403);
        }

        return $next($request);
    }
}
