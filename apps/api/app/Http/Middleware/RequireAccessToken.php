<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\AccessToken;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The endpoints of the CLI (/api/cli/v1) answer personal access tokens only:
 * a browser session keeps the Studio routes, which ask for a recent
 * authentication where these ask for a scope of their own, and a token an
 * OAuth client was issued is not a personal one.
 */
class RequireAccessToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->attributes->get(EnforceAccessToken::ATTRIBUTE);

        if (! $token instanceof AccessToken || $token->kind === 'oauth' || $token->oauth_client_id !== null) {
            return new JsonResponse(['message' => 'This endpoint needs a personal access token.', 'code' => 'token_required'], 403);
        }

        return $next($request);
    }
}
