<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Services\Sso;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SupabaseLaravel\Auth\Exceptions\SsoException;
use SupabaseLaravel\Auth\Models\SsoProvider;
use SupabaseLaravel\Auth\Services\KeyManager;
use SupabaseLaravel\Auth\Support\UrlGuard;
use Throwable;

/**
 * OpenID Connect relying party: authorization code flow with PKCE (S256),
 * `state` and `nonce`. The endpoints come from the discovery document of
 * the issuer; the identity is read from the ID token alone, once its
 * signature (JWKS of the provider), issuer, audience, lifetime and nonce
 * are verified.
 *
 * https://openid.net/specs/openid-connect-core-1_0.html#IDTokenValidation
 */
class OidcClient
{
    /** Asymmetric only: with HS256 the "key" would be the client secret. */
    private const ALGORITHMS = ['RS256' => 'RSA', 'ES256' => 'EC'];

    private const CACHE_PREFIX = 'supabase-auth:sso-oidc:';

    public function __construct(
        private readonly SsoService $sso,
        private readonly UrlGuard $urls,
    ) {}

    public static function available(): bool
    {
        return class_exists(JWT::class);
    }

    /** The redirect URI to register at the provider. */
    public function redirectUri(): string
    {
        return $this->sso->endpoint('sso/callback');
    }

    public static function challenge(string $verifier): string
    {
        return KeyManager::base64url(hash('sha256', $verifier, true));
    }

    /**
     * @throws SsoException
     */
    public function authorizationUrl(SsoProvider $provider, string $state, string $nonce, string $verifier, ?string $loginHint = null): string
    {
        $endpoint = (string) $this->discovery($provider)['authorization_endpoint'];

        $query = array_filter([
            'response_type' => 'code',
            'client_id' => $provider->text('client_id'),
            'redirect_uri' => $this->redirectUri(),
            'scope' => $provider->text('scopes', 'openid email profile'),
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::challenge($verifier),
            'code_challenge_method' => 'S256',
            'login_hint' => $loginHint,
        ], fn (?string $value): bool => $value !== null && $value !== '');

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Trades the authorization code for an ID token and returns who it
     * names.
     *
     * @return array{subject: string, email: string, first_name: ?string, last_name: ?string}
     *
     * @throws SsoException
     */
    public function identity(SsoProvider $provider, string $code, string $nonce, string $verifier): array
    {
        $discovery = $this->discovery($provider);
        $clientId = $provider->text('client_id');
        $secret = $provider->clientSecret();

        if ($secret === null) {
            throw new SsoException('provider_misconfigured', detail: 'The client secret is missing or cannot be decrypted.');
        }

        $form = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->redirectUri(),
            'code_verifier' => $verifier,
        ];

        // client_secret_basic is the default of the specification; the body
        // is only used for a provider that announces it does not take it.
        $methods = $discovery['token_endpoint_auth_methods_supported'] ?? ['client_secret_basic'];
        $request = $this->http()->asForm();

        if (is_array($methods) && ! in_array('client_secret_basic', $methods, true) && in_array('client_secret_post', $methods, true)) {
            $form += ['client_id' => $clientId, 'client_secret' => $secret];
        } else {
            $request = $request->withBasicAuth(rawurlencode($clientId), rawurlencode($secret));
        }

        // Checked again here: the discovery is cached, the address behind the
        // name may have changed since, and this request carries the secret.
        if (($reason = $this->urls->reject((string) $discovery['token_endpoint'])) !== null) {
            throw new SsoException('provider_misconfigured', detail: "The token endpoint is refused: {$reason}");
        }

        try {
            $response = $request->withOptions($this->urls->pinned((string) $discovery['token_endpoint']))->post((string) $discovery['token_endpoint'], $form);
        } catch (ConnectionException $exception) {
            throw new SsoException('provider_unreachable', status: 502, detail: $exception->getMessage());
        }

        $idToken = $response->json('id_token');

        if (! $response->successful() || ! is_string($idToken) || $idToken === '') {
            $error = $response->json('error');

            throw new SsoException('token_exchange_failed', detail: 'The token endpoint answered '.$response->status().(is_string($error) ? ' ('.mb_substr($error, 0, 100).')' : '').'.');
        }

        $claims = $this->verify($provider, $discovery, $idToken, $nonce);

        return $this->who($provider, $claims);
    }

    /**
     * @param  array<string, mixed>  $discovery
     * @return array<string, mixed>
     *
     * @throws SsoException
     */
    private function verify(SsoProvider $provider, array $discovery, string $idToken, string $nonce): array
    {
        $segments = explode('.', $idToken);
        $header = count($segments) === 3 ? json_decode((string) KeyManager::base64urlDecode($segments[0]), true) : null;
        $algorithm = is_array($header) ? ($header['alg'] ?? null) : null;

        if (! is_array($header) || ! is_string($algorithm) || ! isset(self::ALGORITHMS[$algorithm])) {
            throw $this->invalid('The ID token is malformed or signed with an algorithm that is not accepted.');
        }

        $kid = is_string($header['kid'] ?? null) ? $header['kid'] : null;
        $key = $this->key($provider, $discovery, $algorithm, $kid);
        $leeway = max(0, (int) config('supabase-auth.sso.leeway_seconds', 60));

        // The leeway of the library is a static shared with every other
        // user of it in the process: it is put back whatever happens.
        $previous = JWT::$leeway;
        JWT::$leeway = $leeway;

        try {
            // Signature, `exp`, `nbf` and an `iat` in the future.
            $claims = json_decode((string) json_encode(JWT::decode($idToken, $key)), true);
        } catch (Throwable $exception) {
            throw $this->invalid(class_basename($exception).': '.$exception->getMessage());
        } finally {
            JWT::$leeway = $previous;
        }

        if (! is_array($claims)) {
            throw $this->invalid('The claims are not an object.');
        }

        $clientId = $provider->text('client_id');
        $audience = $claims['aud'] ?? null;
        $audiences = is_array($audience) ? $audience : [$audience];
        $now = time();

        if (($claims['iss'] ?? null) !== $discovery['issuer']) {
            throw $this->invalid('Wrong issuer.');
        }

        if (! in_array($clientId, $audiences, true)) {
            throw $this->invalid('The token was not issued to this client (aud).');
        }

        // With several audiences, or as soon as it is present, `azp` says
        // which client asked: it must be this one.
        if ((count($audiences) > 1 || isset($claims['azp'])) && ($claims['azp'] ?? null) !== $clientId) {
            throw $this->invalid('The token was not issued to this client (azp).');
        }

        if (! is_numeric($claims['exp'] ?? null) || ! is_numeric($claims['iat'] ?? null)) {
            throw $this->invalid('`exp` and `iat` are required.');
        }

        // Issued for this sign-in, so no older than a sign-in may last.
        if ($now - (int) $claims['iat'] > max(60, (int) config('supabase-auth.sso.state_ttl_seconds', 600)) + $leeway) {
            throw $this->invalid('The token was issued too long ago.');
        }

        if (! is_string($claims['nonce'] ?? null) || ! hash_equals($nonce, $claims['nonce'])) {
            throw $this->invalid('Wrong nonce.');
        }

        return $claims;
    }

    /**
     * @param  array<string, mixed>  $claims
     * @return array{subject: string, email: string, first_name: ?string, last_name: ?string}
     */
    private function who(SsoProvider $provider, array $claims): array
    {
        $subject = $claims['sub'] ?? null;
        $claim = $provider->text('email_claim', 'email');
        $email = $claims[$claim] ?? null;

        if (! is_string($subject) || $subject === '') {
            throw $this->invalid('`sub` is missing.');
        }

        if (! is_string($email) || $email === '') {
            throw new SsoException('email_missing', 'The provider did not give an e-mail address.', 403);
        }

        // `email_verified` vouches for the claim `email` and for nothing else:
        // a user name that looks like an address (preferred_username, upn)
        // is never covered by it, so such a provider must be trusted
        // explicitly (require_verified_email: false).
        $verified = $claim === 'email' ? ($claims['email_verified'] ?? null) : null;

        if ($provider->setting('require_verified_email', true) !== false && $verified !== true && $verified !== 'true') {
            throw new SsoException('email_not_verified', 'The provider does not vouch for this e-mail address.', 403);
        }

        return [
            'subject' => $subject,
            'email' => $email,
            'first_name' => is_string($claims['given_name'] ?? null) ? $claims['given_name'] : null,
            'last_name' => is_string($claims['family_name'] ?? null) ? $claims['family_name'] : null,
        ];
    }

    /**
     * The endpoints of the provider, from `{issuer}/.well-known/openid-configuration`.
     *
     * @return array<string, mixed>
     *
     * @throws SsoException
     */
    public function discovery(SsoProvider $provider): array
    {
        $issuer = $provider->text('issuer');
        $key = self::CACHE_PREFIX.'discovery:'.hash('sha256', $issuer);
        $cached = Cache::get($key);

        if (is_array($cached)) {
            return $cached;
        }

        $document = $this->fetch(rtrim($issuer, '/').'/.well-known/openid-configuration');

        // The document must be the one of the issuer it was asked to
        // (a trailing slash apart); the tokens are then held to its exact value.
        if (! is_string($document['issuer'] ?? null) || rtrim($document['issuer'], '/') !== rtrim($issuer, '/')) {
            throw new SsoException('provider_misconfigured', detail: 'The discovery document names another issuer.');
        }

        $kept = ['issuer' => $document['issuer']];

        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $name) {
            $url = $document[$name] ?? null;

            if (! is_string($url) || ($reason = $this->urls->reject($url)) !== null) {
                throw new SsoException('provider_misconfigured', detail: "Discovery: `{$name}` is missing or refused. ".($reason ?? ''));
            }

            $kept[$name] = $url;
        }

        if (is_array($document['token_endpoint_auth_methods_supported'] ?? null)) {
            $kept['token_endpoint_auth_methods_supported'] = array_values(array_filter($document['token_endpoint_auth_methods_supported'], 'is_string'));
        }

        Cache::put($key, $kept, now()->addSeconds($this->ttl()));

        return $kept;
    }

    /**
     * The key that signed the token. An unknown `kid` is looked for once
     * in a fresh copy of the JWKS: providers rotate their keys.
     *
     * @param  array<string, mixed>  $discovery
     */
    private function key(SsoProvider $provider, array $discovery, string $algorithm, ?string $kid): Key
    {
        $cacheKey = self::CACHE_PREFIX.'jwks:'.hash('sha256', $provider->text('issuer'));

        foreach ([false, true] as $refresh) {
            $keys = $refresh ? null : Cache::get($cacheKey);

            if (! is_array($keys)) {
                $keys = array_values(array_filter((array) ($this->fetch((string) $discovery['jwks_uri'])['keys'] ?? []), 'is_array'));
                Cache::put($cacheKey, $keys, now()->addSeconds($this->ttl()));
                $refresh = true;
            }

            $candidates = array_values(array_filter($keys, fn (array $jwk): bool => ($jwk['kty'] ?? null) === self::ALGORITHMS[$algorithm]
                && ($jwk['use'] ?? 'sig') === 'sig'
                && ($jwk['alg'] ?? $algorithm) === $algorithm
                && ($kid === null || ($jwk['kid'] ?? null) === $kid)));

            // Without a `kid` the token does not say which key: only an
            // unambiguous set is used.
            if (count($candidates) === 1) {
                try {
                    $key = JWK::parseKey($candidates[0], $algorithm);
                } catch (Throwable $exception) {
                    throw $this->invalid('The signing key of the provider is unusable: '.$exception->getMessage());
                }

                if ($key !== null) {
                    return $key;
                }
            }

            if ($refresh) {
                break;
            }
        }

        throw $this->invalid('No key of the provider matches the token.');
    }

    /**
     * @return array<string, mixed>
     */
    private function fetch(string $url): array
    {
        if (($reason = $this->urls->reject($url)) !== null) {
            throw new SsoException('provider_misconfigured', detail: "{$url} is refused: {$reason}");
        }

        try {
            $response = $this->http()->withOptions($this->urls->pinned($url))->get($url);
        } catch (ConnectionException $exception) {
            throw new SsoException('provider_unreachable', status: 502, detail: $exception->getMessage());
        }

        $document = $response->json();

        if (! $response->successful() || ! is_array($document)) {
            throw new SsoException('provider_unreachable', status: 502, detail: "{$url} answered ".$response->status().'.');
        }

        return $document;
    }

    /**
     * Redirects are never followed: the address check was made on the URL
     * asked for, not on wherever it would send the request next.
     */
    private function http(): PendingRequest
    {
        return Http::timeout(max(1, (int) config('supabase-auth.sso.http_timeout', 10)))->withoutRedirecting()->acceptJson();
    }

    private function ttl(): int
    {
        return max(60, (int) config('supabase-auth.sso.discovery_ttl_seconds', 3600));
    }

    private function invalid(string $detail): SsoException
    {
        return new SsoException('invalid_id_token', 'The identity provider answer could not be verified.', 400, $detail);
    }
}
