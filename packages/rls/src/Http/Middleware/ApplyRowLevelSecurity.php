<?php

namespace SupabaseLaravel\Rls\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use SupabaseLaravel\Rls\Contracts\ClaimsProvider;
use SupabaseLaravel\Rls\RlsManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * `rls` middleware: one transaction per request, `SET LOCAL ROLE` to
 * `authenticated` (user resolved) or `anon`, and the user's claims published
 * as `request.jwt.claims`. Place it AFTER the authentication middleware.
 *
 * Usage: Route::middleware(['auth:sanctum', 'rls'])  or  'rls:web' to resolve
 * the user from a specific guard.
 *
 * The transaction is rolled back when the handler threw (Laravel renders the
 * exception into a response that carries it) or when the status is >= the
 * configured `rls.rollback_from_status`.
 */
class ApplyRowLevelSecurity
{
    public function __construct(
        protected RlsManager $rls,
        protected ClaimsProvider $claims,
        protected Repository $config,
    ) {}

    public function handle(Request $request, Closure $next, ?string $guard = null): Response
    {
        if (! $this->rls->isActive()) {
            return $next($request);
        }

        $user = $request->user($guard);

        [$role, $claims] = $user === null
            ? [$this->rls->roleName('anon'), $this->claims->forAnonymous($request)]
            : [$this->rls->roleName('authenticated'), $this->claims->forUser($user, $request)];

        return $this->rls->as(
            $role,
            $claims,
            fn () => $next($request),
            fn (Response $response) => $this->shouldRollBack($response),
        );
    }

    protected function shouldRollBack(Response $response): bool
    {
        if (isset($response->exception) && $response->exception !== null) {
            return true;
        }

        $threshold = $this->config->get('rls.rollback_from_status', 400);

        return is_int($threshold) && $response->getStatusCode() >= $threshold;
    }
}
