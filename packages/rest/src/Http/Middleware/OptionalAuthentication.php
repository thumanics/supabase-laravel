<?php

namespace SupabaseLaravel\Rest\Http\Middleware;

use Closure;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For tables marked `public`: authenticates the caller when credentials are
 * present (so policies see the user) and lets anonymous callers through
 * otherwise. Usage: `rest.optional-auth:sanctum`.
 */
class OptionalAuthentication
{
    public function __construct(private readonly AuthFactory $auth) {}

    public function handle(Request $request, Closure $next, string ...$guards): Response
    {
        foreach ($guards === [] ? [null] : $guards as $guard) {
            if ($this->auth->guard($guard)->check()) {
                $this->auth->shouldUse($guard ?? $this->auth->getDefaultDriver());
                break;
            }
        }

        return $next($request);
    }
}
