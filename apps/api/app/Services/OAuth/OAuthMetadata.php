<?php

declare(strict_types=1);

namespace App\Services\OAuth;

use App\Services\Tokens\AccessTokenScopes;
use Illuminate\Http\Request;

/**
 * Public URLs of the authorization server and of the protected resource (the
 * MCP endpoint), and the discovery documents RFC 8414 / RFC 9728.
 */
final class OAuthMetadata
{
    public static function issuer(Request $request): string
    {
        $configured = trim((string) config('oauth.issuer', ''));

        // Never the Host header of the request (a client chooses it): the
        // configured issuer, else the application URL.
        return rtrim($configured !== '' ? $configured : (string) config('app.url'), '/');
    }

    public static function resource(Request $request): string
    {
        return self::issuer($request).'/api/mcp';
    }

    public static function resourceMetadataUrl(Request $request): string
    {
        return self::issuer($request).'/.well-known/oauth-protected-resource';
    }

    /**
     * The `WWW-Authenticate` value of a 401 from the MCP endpoint: it points the
     * client at the protected resource metadata (RFC 9728).
     */
    public static function challenge(Request $request, ?string $error = null): string
    {
        $value = 'Bearer resource_metadata="'.self::resourceMetadataUrl($request).'"';

        return $error !== null ? $value.', error="'.$error.'"' : $value;
    }

    /**
     * @return array<string, mixed>
     */
    public static function authorizationServer(Request $request): array
    {
        $issuer = self::issuer($request);

        return array_filter([
            'issuer' => $issuer,
            'authorization_endpoint' => $issuer.'/oauth/authorize',
            'token_endpoint' => $issuer.'/oauth/token',
            'revocation_endpoint' => $issuer.'/oauth/revoke',
            'registration_endpoint' => config('oauth.registration.enabled') ? $issuer.'/oauth/register' : null,
            'scopes_supported' => AccessTokenScopes::ALL,
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'token_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
            'revocation_endpoint_auth_methods_supported' => ['none', 'client_secret_basic', 'client_secret_post'],
            'code_challenge_methods_supported' => ['S256'],
            'authorization_response_iss_parameter_supported' => true,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * @return array<string, mixed>
     */
    public static function protectedResource(Request $request): array
    {
        return [
            'resource' => self::resource($request),
            'authorization_servers' => [self::issuer($request)],
            'bearer_methods_supported' => ['header'],
            'scopes_supported' => [AccessTokenScopes::MCP, ...array_values(array_diff(AccessTokenScopes::grantable(false), [AccessTokenScopes::MCP]))],
            'resource_name' => (string) config('app.name'),
        ];
    }
}
