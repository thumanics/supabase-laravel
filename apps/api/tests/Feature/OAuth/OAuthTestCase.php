<?php

declare(strict_types=1);

namespace Tests\Feature\OAuth;

use App\Models\OAuthClient;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Helpers of the OAuth 2.1 server tests: clients, PKCE pairs, the consent
 * decision sent by a browser session and the token endpoint called as a
 * third-party client would (no cookie, form encoded).
 */
abstract class OAuthTestCase extends AuthTestCase
{
    protected const REDIRECT = 'https://client.test/callback';

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function makeClient(array $overrides = []): OAuthClient
    {
        return OAuthClient::query()->create($overrides + [
            'name' => 'Assistant',
            'redirect_uris' => [self::REDIRECT],
            'type' => OAuthClient::TYPE_PUBLIC,
            'secret_hash' => null,
            'allowed_scopes' => ['mcp', 'rest:read', 'storage:read'],
        ]);
    }

    /**
     * @return array{0: string, 1: string} verifier, S256 challenge
     */
    protected function pkce(): array
    {
        $verifier = Str::random(64);

        return [$verifier, rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=')];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, string>
     */
    protected function authorizeParams(OAuthClient $client, string $challenge, array $overrides = []): array
    {
        return array_filter($overrides + [
            'client_id' => $client->getKey(),
            'redirect_uri' => self::REDIRECT,
            'response_type' => 'code',
            'scope' => 'mcp rest:read',
            'state' => 'xyz-state',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The consent page's POST, from a signed-in browser.
     *
     * @param  array<string, mixed>  $device
     * @param  array<string, string>  $params
     */
    protected function decide(array &$device, array $params, string $decision = 'allow'): TestResponse
    {
        return $this->send($device, 'POST', '/api/oauth/authorize/decision', $params + ['decision' => $decision]);
    }

    /**
     * Allows the request and returns the authorization code of the redirection.
     *
     * @param  array<string, mixed>  $device
     * @param  array<string, string>  $params
     */
    protected function allow(array &$device, array $params): string
    {
        $response = $this->decide($device, $params)->assertOk();
        $query = $this->queryOf((string) $response->json('data.redirect'));

        $this->assertArrayHasKey('code', $query, 'the redirection carries a code');

        return $query['code'];
    }

    /**
     * @return array<string, string>
     */
    protected function queryOf(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return array_map('strval', $query);
    }

    /**
     * @param  array<string, string>  $data
     * @param  array<string, string>  $headers
     */
    protected function tokenRequest(array $data, array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->defaultCookies = [];
        $this->unencryptedCookies = [];

        return $this->post('/oauth/token', $data, $headers + ['Accept' => 'application/json']);
    }

    /**
     * @return array<string, mixed> the token response, after a full code + PKCE flow
     */
    protected function obtainTokens(User $user, OAuthClient $client, string $scope = 'mcp rest:read'): array
    {
        [$verifier, $challenge] = $this->pkce();
        $device = $this->browserLogin($user);
        $code = $this->allow($device, $this->authorizeParams($client, $challenge, ['scope' => $scope]));

        return $this->tokenRequest([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => self::REDIRECT,
            'code_verifier' => $verifier,
            'client_id' => $client->getKey(),
        ])->assertOk()->json();
    }

    protected function mcp(string $accessToken): TestResponse
    {
        $device = ['token' => $accessToken];

        return $this->send($device, 'POST', '/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list']);
    }
}
