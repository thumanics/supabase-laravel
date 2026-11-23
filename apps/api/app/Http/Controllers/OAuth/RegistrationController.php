<?php

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Http\Controllers\Controller;
use App\Models\OAuthClient;
use App\Services\OAuth\OAuthRedirects;
use App\Services\OAuth\OAuthServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /oauth/register: dynamic client registration (RFC 7591) for PUBLIC
 * clients only (no secret, PKCE). Rate limited, capped, switched off with
 * `oauth.registration.enabled`, and limited to the non-administrator scopes
 * of `oauth.registration.scopes`. A dynamic client is unverified: the consent
 * screen says so and shows where the user will be sent back.
 */
class RegistrationController extends Controller
{
    public function __construct(private readonly OAuthServer $server) {}

    public function register(Request $request): JsonResponse
    {
        if (! config('oauth.enabled') || ! config('oauth.registration.enabled')) {
            return $this->error('access_denied', 'Dynamic client registration is disabled.', 404);
        }

        $max = (int) config('oauth.registration.max_clients', 1000);
        if (OAuthClient::query()->whereNull('created_by')->whereNull('revoked_at')->count() >= $max) {
            return $this->error('temporarily_unavailable', 'Too many registered clients.', 429);
        }

        $redirects = $request->input('redirect_uris');
        if (! is_array($redirects) || $redirects === [] || count($redirects) > 10 || ! array_is_list($redirects)) {
            return $this->error('invalid_redirect_uri', 'redirect_uris must be a list of 1 to 10 URIs.');
        }
        foreach ($redirects as $uri) {
            if (! OAuthRedirects::registrable($uri)) {
                return $this->error('invalid_redirect_uri', 'A redirect URI must be absolute https, or http on a loopback address.');
            }
        }
        $redirects = array_values(array_unique($redirects));

        $method = $request->input('token_endpoint_auth_method', 'none');
        if ($method !== 'none') {
            return $this->error('invalid_client_metadata', 'Only public clients (token_endpoint_auth_method none) can register.');
        }

        $grants = $request->input('grant_types', ['authorization_code', 'refresh_token']);
        if (! is_array($grants) || ! in_array('authorization_code', $grants, true) || array_diff($grants, ['authorization_code', 'refresh_token']) !== []) {
            return $this->error('invalid_client_metadata', 'grant_types must be authorization_code and optionally refresh_token.');
        }

        $responses = $request->input('response_types', ['code']);
        if ($responses !== ['code']) {
            return $this->error('invalid_client_metadata', 'response_types must be ["code"].');
        }

        $registrable = array_values((array) config('oauth.registration.scopes', []));
        $scope = $request->input('scope');
        if ($scope === null || $scope === '') {
            $scopes = $registrable;
        } elseif (is_string($scope)) {
            $scopes = array_values(array_unique(preg_split('/\s+/', trim($scope), -1, PREG_SPLIT_NO_EMPTY) ?: []));
            if ($scopes === [] || array_diff($scopes, $registrable) !== []) {
                return $this->error('invalid_client_metadata', 'The requested scopes cannot be registered.');
            }
        } else {
            return $this->error('invalid_client_metadata', 'scope must be a string.');
        }

        $client = OAuthClient::query()->create([
            'name' => $this->name($request->input('client_name')),
            'redirect_uris' => $redirects,
            'type' => OAuthClient::TYPE_PUBLIC,
            'secret_hash' => null,
            'created_by' => null,
            'allowed_scopes' => $scopes,
        ]);

        $this->server->audit('oauth.client_registered', null, ['client_id' => $client->getKey(), 'name' => $client->name, 'redirect_uris' => $redirects, 'ip' => $request->ip()]);

        return (new JsonResponse([
            'client_id' => $client->getKey(),
            'client_id_issued_at' => $client->created_at?->getTimestamp() ?? time(),
            'client_name' => $client->name,
            'redirect_uris' => $redirects,
            'token_endpoint_auth_method' => 'none',
            'grant_types' => array_values($grants),
            'response_types' => ['code'],
            'scope' => implode(' ', $scopes),
        ], 201))->header('Cache-Control', 'no-store');
    }

    /**
     * The name is shown to users on the consent screen: plain text, no markup, bounded.
     */
    private function name(mixed $name): string
    {
        $clean = is_string($name) ? trim((string) preg_replace('/[\x00-\x1f\x7f]+/u', ' ', strip_tags($name))) : '';

        return $clean === '' ? 'Unnamed application' : mb_substr($clean, 0, 120);
    }

    private function error(string $error, string $description, int $status = 400): JsonResponse
    {
        return (new JsonResponse(['error' => $error, 'error_description' => $description], $status))->header('Cache-Control', 'no-store');
    }
}
