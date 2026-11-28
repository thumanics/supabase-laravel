<?php

namespace App\Http\Middleware;

use App\Helpers\ResponseServer;
use App\Projects\ServiceRoleRoutes;
use Closure;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Redirect;

class EnsureEmailIsVerified
{
    /**
     * Specify the redirect route for the middleware.
     *
     * @param  string  $route
     * @return string
     */
    public static function redirectTo($route)
    {
        return static::class.':'.$route;
    }

    /**
     * Handle an incoming request. Without a user, a project's secret key
     * passes on the routes ServiceRoleRoutes admits: no account to verify.
     *
     * @param  Request  $request
     * @param  string|null  $redirectToRoute
     * @return Response|RedirectResponse|null
     */
    public function handle($request, Closure $next, $redirectToRoute = null)
    {
        if ($request->user() === null && ServiceRoleRoutes::admits($request)) {
            return $next($request);
        }

        if (! $request->user() ||
            ($request->user() instanceof MustVerifyEmail &&
            ! $request->user()->hasVerifiedEmail())) {
            return $request->expectsJson()
                    ? $this->failed()
                    : $this->failed();
        }

        return $next($request);
    }

    public function failed()
    {

        return ResponseServer::emailVerifyFailed();
    }
}
