<?php

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Impersonation\ImpersonationManager;
use App\Services\OAuth\AuthorizationRequest;
use App\Services\OAuth\OAuthException;
use App\Services\OAuth\OAuthServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The authorization endpoint of the OAuth 2.1 server.
 *
 * - GET  /oauth/authorize                 validates the request (client, exact redirect_uri, PKCE S256) and
 *                                          sends the browser to the consent page of the front, which asks for
 *                                          the sign-in first when there is no session
 * - GET  /api/oauth/authorization         (session) what the consent page shows: client, scopes, redirect host
 * - POST /api/oauth/authorize/decision    (session + CSRF, never a token) the user's answer: returns the
 *                                          redirection back to the client, with a code or access_denied
 *
 * The request is validated again at the decision: the consent page is never trusted.
 */
class AuthorizationController extends Controller
{
    /** @var list<string> */
    private const PARAMETERS = ['client_id', 'redirect_uri', 'response_type', 'scope', 'state', 'code_challenge', 'code_challenge_method', 'resource'];

    public function __construct(private readonly OAuthServer $server) {}

    public function authorize(Request $request): RedirectResponse|JsonResponse
    {
        if (! config('oauth.enabled')) {
            return $this->failure(new OAuthException('temporarily_unavailable', 'OAuth is disabled.', 404));
        }

        $params = $this->parameters($request);

        try {
            $this->server->validateAuthorization($params, null);
        } catch (OAuthException $e) {
            // A dynamically registered client is anybody's: redirecting its
            // errors before any user action would make this host an open
            // redirector (RFC 9700 4.11.2).
            $client = $this->server->findClient(is_string($params['client_id'] ?? null) ? $params['client_id'] : null);
            if ($e->redirectable && is_string($params['redirect_uri'] ?? null) && $client !== null && ! $client->isDynamic()) {
                return $this->noStore(redirect()->away($this->server->redirectUrl($params['redirect_uri'], $this->errorParameters($e), $this->state($params), $request)));
            }

            return $this->failure($e);
        }

        $consent = rtrim((string) config('app.url_frontend'), '/').'/oauth/consent?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return $this->noStore(redirect()->away($consent));
    }

    public function context(Request $request): JsonResponse
    {
        if (! config('oauth.enabled')) {
            return $this->failure(new OAuthException('temporarily_unavailable', 'OAuth is disabled.', 404));
        }

        try {
            $authorization = $this->server->validateAuthorization($this->parameters($request), $this->user($request));
        } catch (OAuthException $e) {
            return $this->failure($e, 422);
        }

        return (new JsonResponse(['data' => $this->present($authorization)]))->header('Cache-Control', 'no-store');
    }

    public function decision(Request $request): JsonResponse
    {
        if (! config('oauth.enabled')) {
            return $this->failure(new OAuthException('temporarily_unavailable', 'OAuth is disabled.', 404));
        }

        if (app(ImpersonationManager::class)->active()) {
            return new JsonResponse(['message' => __('vault.impersonation_forbidden'), 'error' => 'impersonation_forbidden'], 403);
        }

        $user = $this->user($request);
        $params = $this->parameters($request);
        $allow = $request->input('decision') === 'allow';

        if (! $allow && $request->input('decision') !== 'deny') {
            return $this->failure(new OAuthException('invalid_request', 'decision must be allow or deny.'), 422);
        }

        try {
            $authorization = $this->server->validateAuthorization($params, $user);
        } catch (OAuthException $e) {
            if ($e->redirectable && is_string($params['redirect_uri'] ?? null)) {
                return $this->redirection($this->server->redirectUrl($params['redirect_uri'], $this->errorParameters($e), $this->state($params), $request));
            }

            return $this->failure($e, 422);
        }

        if (! $allow) {
            $this->server->audit('oauth.consent_denied', $user, ['client_id' => $authorization->client->getKey(), 'client' => $authorization->client->name, 'scopes' => $authorization->scopes, 'ip' => $request->ip()]);

            return $this->redirection($this->server->redirectUrl($authorization->redirectUri, ['error' => 'access_denied'], $authorization->state, $request));
        }

        $code = $this->server->issueCode($authorization, $user);
        $this->server->audit('oauth.consent_granted', $user, ['client_id' => $authorization->client->getKey(), 'client' => $authorization->client->name, 'scopes' => $authorization->scopes, 'ip' => $request->ip()]);

        return $this->redirection($this->server->redirectUrl($authorization->redirectUri, ['code' => $code], $authorization->state, $request));
    }

    private function redirection(string $url): JsonResponse
    {
        return (new JsonResponse(['data' => ['redirect' => $url]]))->header('Cache-Control', 'no-store');
    }

    /**
     * @return array<string, string>
     */
    private function parameters(Request $request): array
    {
        $params = [];

        foreach (self::PARAMETERS as $key) {
            $value = $request->input($key);
            if (is_string($value) && $value !== '') {
                $params[$key] = $value;
            }
        }

        return $params;
    }

    /**
     * @param  array<string, string>  $params
     */
    private function state(array $params): ?string
    {
        return isset($params['state']) && strlen($params['state']) <= 512 ? $params['state'] : null;
    }

    /**
     * @return array<string, string>
     */
    private function errorParameters(OAuthException $e): array
    {
        return ['error' => $e->error, 'error_description' => $e->getMessage()];
    }

    private function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(AuthorizationRequest $authorization): array
    {
        $parts = parse_url($authorization->redirectUri);

        return [
            'client' => [
                'id' => $authorization->client->getKey(),
                'name' => $authorization->client->name,
                'dynamic' => $authorization->client->isDynamic(),
                'confidential' => $authorization->client->isConfidential(),
            ],
            'scopes' => $authorization->scopes,
            'redirect_host' => is_array($parts) ? (string) ($parts['host'] ?? '') : '',
        ];
    }

    private function failure(OAuthException $e, ?int $status = null): JsonResponse
    {
        return (new JsonResponse(['error' => $e->error, 'error_description' => $e->getMessage(), 'message' => $e->getMessage()], $status ?? $e->status))->header('Cache-Control', 'no-store');
    }

    private function noStore(RedirectResponse $response): RedirectResponse
    {
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
