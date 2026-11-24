<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Platform\Console\PlatformAuth;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sensitive actions of the console (deleting a project, issuing a key,
 * changing limits): the administrator must have given password and code
 * recently (`POST /platform/v1/auth/reauth`), or the answer is 403
 * `reauthentication_required`. A platform key is its own proof: it passes.
 */
class RequirePlatformReauth
{
    public function __construct(private readonly PlatformAuth $auth) {}

    public function handle(Request $request, Closure $next): Response
    {
        $session = AuthenticatePlatform::sessionOf($request);

        if ($session !== null && ! $this->auth->recentlyAuthenticated($session)) {
            return response()->json([
                'error' => 'reauthentication_required',
                'message' => 'Confirm your password and your authenticator code first.',
            ], 403);
        }

        return $next($request);
    }
}
