<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Platform\PlatformKeyScopes;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the scopes and the project restriction of a platform API key to the
 * route it calls (PlatformKeyScopes). A route that is not mapped is refused to
 * every key; a key restricted to projects reaches only the routes of those
 * projects (no listing, no creation). A console session is not concerned.
 */
class EnforcePlatformKeyScope
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = AuthenticatePlatformKey::keyOf($request);

        if ($key === null) {
            return $next($request);
        }

        $needs = PlatformKeyScopes::required($request);

        if ($needs === null || ! $key->can($needs)) {
            return $this->refuse($needs);
        }

        if ($key->isRestrictedToProjects()) {
            $ref = $request->route('ref');

            if (! is_string($ref) || ! $key->allowsProject($ref)) {
                return $this->refuse($needs);
            }
        }

        return $next($request);
    }

    private function refuse(?string $needs): Response
    {
        return response()->json([
            'error' => 'insufficient_scope',
            'message' => 'This API key may not do this.',
            'required_scope' => $needs,
        ], 403);
    }
}
