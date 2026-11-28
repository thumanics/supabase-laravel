<?php

declare(strict_types=1);

namespace App\Projects;

use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Contracts\ServiceCaller;

/**
 * The service of the auth package's administration (`auth.admin`): a
 * project's secret key without user credentials, on a route
 * ServiceRoleRoutes admits. Single mode: never (no project key).
 */
final class AuthServiceCaller implements ServiceCaller
{
    public function actsAsService(Request $request): bool
    {
        return $request->user() === null && ServiceRoleRoutes::admits($request);
    }
}
