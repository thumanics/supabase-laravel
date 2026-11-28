<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Middleware;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Router;
use SupabaseLaravel\Auth\Support\ServiceRole;
use SupabaseLaravel\Auth\Support\Users;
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
            if (($refusal = $this->serviceOverreach($request, $mode)) !== null) {
                return $refusal;
            }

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

    /**
     * The service key acts on the accounts of the project, never on its
     * administrators (`supabase-auth.admin_roles`): an administrator opens
     * the Studio (SQL writes, roles, keys), which is more than service_role
     * may do. So a write of the service never targets an administrator and
     * never gives an administrator role.
     */
    private function serviceOverreach(Request $request, ?string $mode): ?JsonResponse
    {
        $adminRoles = array_values(array_map('strval', (array) config('supabase-auth.admin_roles', ['admin'])));

        if ($adminRoles === [] || $mode !== 'write') {
            return null;
        }

        $role = $request->input('role');
        if (is_string($role) && in_array($role, $adminRoles, true)) {
            return $this->refuse('An administrator role cannot be given with the service key.');
        }

        $target = $request->route('user');
        if (is_scalar($target) && (string) $target !== '') {
            $user = Users::findById((string) $target);
            if ($user !== null && method_exists($user, 'hasAnyRole') && $user->hasAnyRole($adminRoles)) {
                return $this->refuse('The service key cannot act on an administrator.');
            }
        }

        return null;
    }

    private function refuse(string $message): JsonResponse
    {
        return new JsonResponse(['code' => 403, 'error_code' => 'admin_target', 'msg' => $message], 403);
    }
}
