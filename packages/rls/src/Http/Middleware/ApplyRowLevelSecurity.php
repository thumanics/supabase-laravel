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
 * `authenticated` (user resolved), `service_role` (no user, and a trusted
 * middleware vouched for a secret API key with SERVICE_ATTRIBUTE) or `anon`,
 * and the claims published as `request.jwt.claims`. The role's timeouts
 * (`rls.role_timeouts`) are set with it, transaction-local. Place it AFTER
 * the authentication middleware.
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
    /**
     * Request attribute (true) set by the application when the request
     * presented a verified secret key and no user credentials: without a
     * user, the request runs as the service role (bypasses RLS), as a
     * Supabase secret key does. Never derived from client input.
     */
    public const SERVICE_ATTRIBUTE = 'rls.service_key';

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

        [$key, $claims] = match (true) {
            $user !== null => ['authenticated', $this->claims->forUser($user, $request)],
            self::actsAsService($request) => ['service', $this->claims->forService()],
            default => ['anon', $this->claims->forAnonymous($request)],
        };

        return $this->rls->as(
            $this->rls->roleName($key),
            $claims,
            fn () => $next($request),
            fn (Response $response) => $this->shouldRollBack($response),
            $this->rls->roleSettings($key),
        );
    }

    /**
     * Whether the request carries the service attribute (a user still wins).
     */
    public static function actsAsService(Request $request): bool
    {
        return $request->attributes->get(self::SERVICE_ATTRIBUTE) === true;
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
