<?php

namespace Tests\Feature\Rls\Support;

use Closure;
use Illuminate\Http\Request;
use SupabaseLaravel\Rls\Http\Middleware\ApplyRowLevelSecurity;
use Symfony\Component\HttpFoundation\Response;

/**
 * Test middleware: vouches for the request the way VerifyProjectApiKey does
 * for a verified secret key (ApplyRowLevelSecurity::SERVICE_ATTRIBUTE).
 */
class ActAsServiceKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(ApplyRowLevelSecurity::SERVICE_ATTRIBUTE, true);

        return $next($request);
    }
}
