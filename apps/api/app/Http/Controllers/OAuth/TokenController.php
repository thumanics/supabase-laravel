<?php

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Http\Controllers\Controller;
use App\Services\OAuth\OAuthException;
use App\Services\OAuth\OAuthServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * POST /oauth/token (authorization_code, refresh_token) and POST /oauth/revoke
 * (RFC 7009). Form encoded; confidential clients authenticate with
 * client_secret_basic or client_secret_post. Never reachable with a token.
 */
class TokenController extends Controller
{
    public function __construct(private readonly OAuthServer $server) {}

    public function token(Request $request): JsonResponse
    {
        if (! config('oauth.enabled')) {
            return $this->error(new OAuthException('temporarily_unavailable', 'OAuth is disabled.', 404));
        }

        try {
            $client = $this->server->authenticateClient($request);
            $params = $request->input();

            $body = match ($request->input('grant_type')) {
                'authorization_code' => $this->server->grantAuthorizationCode($client, $params, $request),
                'refresh_token' => $this->server->grantRefreshToken($client, $params, $request),
                default => throw new OAuthException('unsupported_grant_type', 'Only authorization_code and refresh_token are supported.'),
            };
        } catch (OAuthException $e) {
            return $this->error($e, str_starts_with((string) $request->header('Authorization'), 'Basic ') && $e->status === 401);
        }

        return $this->noStore(new JsonResponse($body));
    }

    public function revoke(Request $request): Response|JsonResponse
    {
        if (! config('oauth.enabled')) {
            return $this->error(new OAuthException('temporarily_unavailable', 'OAuth is disabled.', 404));
        }

        try {
            $client = $this->server->authenticateClient($request);
        } catch (OAuthException $e) {
            return $this->error($e, str_starts_with((string) $request->header('Authorization'), 'Basic ') && $e->status === 401);
        }

        $token = $request->input('token');
        if (! is_string($token) || $token === '') {
            return $this->error(new OAuthException('invalid_request', 'token is required.'));
        }

        $this->server->revokeToken($client, $token);

        return $this->noStore(new Response('', 200));
    }

    private function error(OAuthException $e, bool $basic = false): JsonResponse
    {
        $response = $this->noStore(new JsonResponse(['error' => $e->error, 'error_description' => $e->getMessage()], $e->status));

        if ($basic) {
            $response->headers->set('WWW-Authenticate', 'Basic realm="oauth"');
        }

        return $response;
    }

    /**
     * @template T of \Symfony\Component\HttpFoundation\Response
     *
     * @param  T  $response
     * @return T
     */
    private function noStore($response)
    {
        $response->headers->set('Cache-Control', 'no-store');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
