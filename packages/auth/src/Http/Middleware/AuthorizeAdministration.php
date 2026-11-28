<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Middleware;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Router;
use SupabaseLaravel\Auth\Support\ServiceRole;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `auth.admin[:write]`, the gate of the GoTrue administration
 * (/auth/v1/admin/users, generate_link, invite, sessions, factors).
 *
 * A person goes through `supabase-auth.routes.admin_middleware` (the
 * administrator role and whatever the application adds), and through
 * `auth.reauth` before a write. The service (Supabase's `service_role`,
 * ServiceRole::admits: no user, and the application's ServiceCaller admits
 * the request) skips both, as GoTrue lets its service key administer the
 * accounts: the request is marked so the Form Requests let it through and
 * the audit log records `service_role`.
 */
class AuthorizeAdministration
{
    public function __construct(
        private readonly Container $container,
        private readonly Router $router,
    ) {}

    public function handle(Request $request, Closure $next, ?string $mode = null): Response
    {
        if (ServiceRole::admits($request)) {
            $request->attributes->set(ServiceRole::ATTRIBUTE, true);

            return $next($request);
        }

        $middleware = (array) config('supabase-auth.routes.admin_middleware', []);

        if ($mode === 'write') {
            array_unshift($middleware, 'auth.reauth');
        }

        if ($middleware === []) {
            return $next($request);
        }

        $response = (new Pipeline($this->container))
            ->send($request)
            ->through($this->router->resolveMiddleware($middleware))
            ->then(static fn (Request $request): mixed => $next($request));

        return $response instanceof Response ? $response : $this->router->prepareResponse($request, $response);
    }
}
