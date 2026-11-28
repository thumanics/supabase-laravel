<?php

declare(strict_types=1);

namespace App\Projects;

use App\Http\Middleware\VerifyProjectApiKey;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Where a project's secret key acts as Supabase's `service_role`: the data
 * paths only (/rest/v1, /graphql/v1, /storage/v1). There, a request that
 * VerifyProjectApiKey marked as service (a verified secret key and no user
 * credentials) gets through the user gates (`auth:sanctum`, `verified`)
 * without a user, every Laravel policy check allows it (Gate::before,
 * ProjectsServiceProvider) and the `rls` middleware runs it as
 * `service_role`.
 *
 * Default deny: a route without a name, or with one outside ADMITTED, never
 * admits the service, whatever key it carries (Studio, the platform API,
 * the application's own /api routes, /auth/v1 — whose administration keeps
 * needing an administrator: role, second factor and recent authentication).
 * The Studio views of the data paths (EXCLUDED) are not data either.
 *
 * A user always wins: the gates only admit the service when they resolved no
 * user, and the policies only allow it without one.
 */
final class ServiceRoleRoutes
{
    /** Names of the routes the service may reach (Str::is patterns). */
    public const ADMITTED = ['rest.*', 'graphql', 'supabase-storage.*'];

    /** Studio catalogues and the S3 protocol (its own access keys), among the above. */
    public const EXCLUDED = ['rest.admin.*', 'supabase-storage.admin.*', 'supabase-storage.s3'];

    /**
     * Whether the request runs as the service on its route.
     */
    public static function admits(Request $request): bool
    {
        if (! VerifyProjectApiKey::actsAsService($request)) {
            return false;
        }

        $route = $request->route();

        return $route instanceof Route && self::admitsRoute($route);
    }

    /**
     * Whether a route takes the service (named, admitted and not excluded).
     */
    public static function admitsRoute(Route $route): bool
    {
        $name = $route->getName();

        return $name !== null
            && $route->named(...self::ADMITTED)
            && ! $route->named(...self::EXCLUDED);
    }
}
