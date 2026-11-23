<?php

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Http\Controllers\Controller;
use App\Services\OAuth\OAuthMetadata;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /.well-known/oauth-authorization-server (RFC 8414) and
 * GET /.well-known/oauth-protected-resource (RFC 9728, the MCP endpoint).
 */
class MetadataController extends Controller
{
    public function authorizationServer(Request $request): JsonResponse
    {
        return $this->document($this->enabled() ? OAuthMetadata::authorizationServer($request) : null);
    }

    public function protectedResource(Request $request): JsonResponse
    {
        return $this->document($this->enabled() ? OAuthMetadata::protectedResource($request) : null);
    }

    private function enabled(): bool
    {
        return (bool) config('oauth.enabled');
    }

    /**
     * @param  array<string, mixed>|null  $body
     */
    private function document(?array $body): JsonResponse
    {
        if ($body === null) {
            return new JsonResponse(['error' => 'not_found'], 404);
        }

        return (new JsonResponse($body, 200, [], JSON_UNESCAPED_SLASHES))->header('Cache-Control', 'public, max-age=300');
    }
}
