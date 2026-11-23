<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\EnforceAccessToken;
use App\Mcp\McpContext;
use App\Mcp\McpServer;
use App\Models\AccessToken;
use App\Models\User;
use App\Services\OAuth\OAuthMetadata;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;

/**
 * POST /api/mcp: Model Context Protocol, "Streamable HTTP" transport with plain
 * JSON responses (no SSE stream, so GET answers 405). Personal access tokens
 * only: a session cookie never authenticates here (no CSRF surface), the scope
 * `mcp` is enforced by EnforceAccessToken and each tool asks for its own scopes.
 */
class McpController extends Controller
{
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;

    public function __construct(private readonly McpServer $server) {}

    public function handle(Request $request): JsonResponse|Response
    {
        $token = $request->attributes->get(EnforceAccessToken::ATTRIBUTE);
        $owner = $token instanceof AccessToken ? $token->owner : null;

        if (! $token instanceof AccessToken || ! $owner instanceof User) {
            return $this->reply(McpServer::error(null, -32001, __('mcp.unauthorized')), 401)->header('WWW-Authenticate', OAuthMetadata::challenge($request));
        }

        $body = (string) $request->getContent();
        if (strlen($body) > (int) config('mcp.max_request_bytes', 256 * 1024)) {
            return $this->reply(McpServer::error(null, McpServer::INVALID_REQUEST, __('mcp.too_large')), 413);
        }

        $message = json_decode($body, true, 64);
        if ($body === '' || json_last_error() !== JSON_ERROR_NONE) {
            return $this->reply(McpServer::error(null, McpServer::PARSE_ERROR, 'Parse error.'), 400);
        }

        // The tools run as the owner of the token.
        Auth::shouldUse('access-token');

        $response = $this->server->handle($message, new McpContext($request, $token, $owner));

        if ($response === null) {
            return new Response('', 202);
        }

        $status = isset($response['error']['code']) && in_array($response['error']['code'], [McpServer::INVALID_REQUEST], true) ? 400 : 200;

        return $this->reply($response, $status);
    }

    public function notAllowed(): JsonResponse
    {
        return $this->reply(McpServer::error(null, McpServer::INVALID_REQUEST, 'Use POST.'), 405)->header('Allow', 'POST');
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function reply(array $payload, int $status): JsonResponse
    {
        return (new JsonResponse($payload, $status, [], self::JSON_FLAGS))->header('Cache-Control', 'no-store');
    }
}
