<?php

namespace App\Http\Middleware;

use App\Helpers\ResponseServer;
use App\Projects\ServiceRoleRoutes;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Auth\Middleware\Authenticate as Middleware;
use Illuminate\Http\Request;

class Authenticate extends Middleware
{
    /**
     * API only: never redirect, always answer 401 JSON.
     */
    protected function redirectTo(Request $request): ?string
    {
        return null;
    }

    /**
     * The former implementation copied an unencrypted `jwt` cookie into the
     * Authorization header, which turned every cookie-bearing request into a
     * Bearer request that Sanctum never CSRF-checks (security audit, VULN-009).
     * Authentication now relies on the Sanctum session for the SPA and on an
     * explicit Bearer header for API clients.
     *
     * Without a user, a project's secret key passes on the data paths and
     * the administration of the accounts (ServiceRoleRoutes): Supabase's
     * `service_role`.
     */
    public function handle($request, Closure $next, ...$guards)
    {
        try {
            $this->authenticate($request, $guards);
        } catch (AuthenticationException) {
            if (ServiceRoleRoutes::admits($request)) {
                return $next($request);
            }

            return ResponseServer::unauthorization();
        }

        return $next($request);
    }
}
