<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cli;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnforceAccessToken;
use App\Models\AccessToken;
use App\Projects\ProjectContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/cli/v1/whoami: whose token this is, what it may do and which
 * installation (or project) answers. Any valid personal access token.
 */
class WhoamiController extends Controller
{
    public function __invoke(Request $request, ProjectContext $context): JsonResponse
    {
        $user = $request->user();
        $token = $request->attributes->get(EnforceAccessToken::ATTRIBUTE);

        return new JsonResponse(['data' => [
            'email' => $user?->email,
            'admin' => (bool) $user?->hasRole('admin'),
            'token' => $token instanceof AccessToken ? [
                'name' => $token->name,
                'scopes' => $token->scopes,
                'expires_at' => $token->expires_at->toIso8601String(),
            ] : null,
            'project' => [
                'ref' => $context->current()->ref,
                'name' => (string) config('app.name'),
                'mode' => $context->mode(),
            ],
        ]]);
    }
}
