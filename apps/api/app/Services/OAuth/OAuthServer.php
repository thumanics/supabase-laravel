<?php

declare(strict_types=1);

namespace App\Services\OAuth;

use App\Models\AccessToken;
use App\Models\OAuthAuthCode;
use App\Models\OAuthClient;
use App\Models\OAuthRefreshToken;
use App\Models\User;
use App\Services\Tokens\AccessTokens;
use App\Services\Tokens\AccessTokenScopes;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use SupabaseLaravel\Rls\Facades\Rls;

/**
 * The rules of the OAuth 2.1 authorization server: authorization code with a
 * mandatory PKCE S256 challenge, exact redirect_uri, rotating refresh tokens
 * with reuse detection. The access tokens are rows of `access_tokens`
 * (AccessTokens::createForOAuth), so EnforceAccessToken, the scopes and every
 * revocation of the personal tokens apply to them unchanged.
 */
class OAuthServer
{
    public const REFRESH_PREFIX = 'sl_ort_';

    private const VERIFIER = '/^[A-Za-z0-9\-._~]{43,128}$/';

    public function __construct(private readonly AccessTokens $tokens) {}

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    public function findClient(?string $id): ?OAuthClient
    {
        return is_string($id) && Str::isUuid($id) ? OAuthClient::query()->find($id) : null;
    }

    /**
     * Validates the parameters of GET /oauth/authorize. Without a user the
     * scopes are only intersected with the client's (the user is not known yet).
     *
     * @param  array<string, mixed>  $params
     *
     * @throws OAuthException
     */
    public function validateAuthorization(array $params, ?User $user): AuthorizationRequest
    {
        $client = $this->findClient($this->string($params, 'client_id'));
        if ($client === null || $client->isRevoked()) {
            throw new OAuthException('invalid_request', 'Unknown client.', 400);
        }

        $redirect = $this->string($params, 'redirect_uri');
        if ($redirect === null || ! OAuthRedirects::matches($client, $redirect)) {
            throw new OAuthException('invalid_request', 'The redirect_uri is not registered for this client.', 400);
        }

        if ($this->string($params, 'response_type') !== 'code') {
            throw new OAuthException('unsupported_response_type', 'Only response_type=code is supported.', 400, true);
        }

        $challenge = $this->string($params, 'code_challenge');
        if ($challenge === null || preg_match(self::VERIFIER, $challenge) !== 1) {
            throw new OAuthException('invalid_request', 'A PKCE code_challenge is required.', 400, true);
        }
        if ($this->string($params, 'code_challenge_method') !== 'S256') {
            throw new OAuthException('invalid_request', 'code_challenge_method must be S256.', 400, true);
        }

        $resource = $this->string($params, 'resource');
        if ($resource !== null && rtrim($resource, '/') !== rtrim(OAuthMetadata::resource(request()), '/')) {
            throw new OAuthException('invalid_target', 'Unknown resource.', 400, true);
        }

        $state = $this->string($params, 'state');
        if ($state !== null && strlen($state) > 512) {
            throw new OAuthException('invalid_request', 'The state is too long.', 400, true);
        }

        $requested = $this->requestedScopes($this->string($params, 'scope'));
        $scopes = $this->effectiveScopes($client, $requested, $user);
        if ($scopes === []) {
            throw new OAuthException('invalid_scope', 'None of the requested scopes can be granted.', 400, true);
        }

        return new AuthorizationRequest($client, $redirect, $scopes, $state, $challenge);
    }

    /**
     * @return list<string>
     *
     * @throws OAuthException
     */
    public function requestedScopes(?string $scope): array
    {
        $list = $scope === null ? [] : array_values(array_unique(preg_split('/\s+/', trim($scope), -1, PREG_SPLIT_NO_EMPTY) ?: []));

        if ($list === []) {
            return array_values((array) config('oauth.default_scopes', ['mcp']));
        }

        if (array_diff($list, AccessTokenScopes::ALL) !== []) {
            throw new OAuthException('invalid_scope', 'Unknown scope.', 400, true);
        }

        return $list;
    }

    /**
     * requested ∩ the client's allowed scopes ∩ what the user may hold
     * (administrator scopes for an administrator only).
     *
     * @param  list<string>  $requested
     * @return list<string>
     */
    public function effectiveScopes(OAuthClient $client, array $requested, ?User $user): array
    {
        $scopes = array_intersect($requested, $client->allowed_scopes);

        if ($user !== null) {
            $scopes = array_intersect($scopes, AccessTokenScopes::grantable($user->hasRole('admin')));
        }

        return array_values($scopes);
    }

    /**
     * Stores a code for the user's consent and returns it (shown once, in the redirection).
     */
    public function issueCode(AuthorizationRequest $request, User $user): string
    {
        $plain = Str::random(64);

        OAuthAuthCode::query()->create([
            'code_hash' => self::hash($plain),
            'client_id' => $request->client->getKey(),
            'user_id' => $user->getKey(),
            'scopes' => $request->scopes,
            'redirect_uri' => $request->redirectUri,
            'code_challenge' => $request->codeChallenge,
            'expires_at' => now()->addSeconds(max(1, (int) config('oauth.auth_code_ttl', 60))),
        ]);

        return $plain;
    }

    /**
     * The redirection back to the client: query parameters appended to its
     * registered redirect_uri, with `state` and the issuer (RFC 9207).
     *
     * @param  array<string, string>  $params
     */
    public function redirectUrl(string $redirectUri, array $params, ?string $state, Request $request): string
    {
        if ($state !== null) {
            $params['state'] = $state;
        }
        $params['iss'] = OAuthMetadata::issuer($request);

        return $redirectUri.(str_contains($redirectUri, '?') ? '&' : '?').http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Client authentication of the token and revocation endpoints:
     * client_secret_basic, client_secret_post (confidential) or client_id alone (public).
     *
     * @throws OAuthException
     */
    public function authenticateClient(Request $request): OAuthClient
    {
        $id = null;
        $secret = null;
        $basic = false;

        $header = (string) $request->header('Authorization', '');
        if (stripos($header, 'Basic ') === 0) {
            $decoded = base64_decode(trim(substr($header, 6)), true);
            if ($decoded !== false && str_contains($decoded, ':')) {
                [$id, $secret] = array_map('urldecode', explode(':', $decoded, 2));
                $basic = true;
            }
        }

        if (! $basic) {
            $id = $this->string($request->input(), 'client_id');
            $secret = $this->string($request->input(), 'client_secret');
        }

        $client = $this->findClient($id);
        if ($client === null || $client->isRevoked()) {
            throw new OAuthException('invalid_client', 'Client authentication failed.', 401);
        }

        if ($client->isConfidential()) {
            if ($secret === null || $secret === '' || $client->secret_hash === null || ! hash_equals($client->secret_hash, self::hash($secret))) {
                throw new OAuthException('invalid_client', 'Client authentication failed.', 401);
            }
        } elseif ($secret !== null && $secret !== '') {
            throw new OAuthException('invalid_client', 'A public client has no secret.', 401);
        }

        return $client;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws OAuthException
     */
    public function grantAuthorizationCode(OAuthClient $client, array $params, Request $request): array
    {
        $plain = $this->string($params, 'code');
        $verifier = $this->string($params, 'code_verifier');
        $redirect = $this->string($params, 'redirect_uri');

        if ($plain === null || $verifier === null) {
            throw new OAuthException('invalid_request', 'code and code_verifier are required.');
        }

        $code = OAuthAuthCode::query()->where('code_hash', self::hash($plain))->first();
        if ($code === null || $code->client_id !== $client->getKey()) {
            throw new OAuthException('invalid_grant', 'The code is invalid.');
        }

        // The claim is atomic: of two concurrent exchanges only one wins.
        $claimed = OAuthAuthCode::query()->whereKey($code->getKey())->whereNull('used_at')->toBase()->update(['used_at' => now(), 'updated_at' => now()]);

        if ($claimed !== 1) {
            // A code is single use: a second presentation means it leaked. Whatever it issued is revoked.
            $this->revokeFamily($code->getKey(), 'code_reused', $code->access_token_id);
            $this->audit('oauth.code_reused', User::query()->find($code->user_id), ['client_id' => $client->getKey(), 'ip' => $request->ip()]);

            throw new OAuthException('invalid_grant', 'The code was already used.');
        }

        if ($code->expires_at->isPast()) {
            throw new OAuthException('invalid_grant', 'The code expired.');
        }

        if ($redirect === null || $redirect !== $code->redirect_uri) {
            throw new OAuthException('invalid_grant', 'The redirect_uri does not match the authorization request.');
        }

        if (preg_match(self::VERIFIER, $verifier) !== 1 || ! hash_equals($code->code_challenge, self::s256($verifier))) {
            throw new OAuthException('invalid_grant', 'The code_verifier does not match.');
        }

        $user = $this->activeUser($code->user_id);
        $scopes = $this->effectiveScopes($client, $code->scopes, $user);
        if ($scopes === []) {
            throw new OAuthException('invalid_grant', 'The grant no longer holds any scope.');
        }

        $issued = $this->issue($client, $user, $scopes, $code->getKey(), null);
        OAuthAuthCode::query()->whereKey($code->getKey())->toBase()->update(['access_token_id' => $issued['access_token_id']]);

        return $issued['response'];
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     *
     * @throws OAuthException
     */
    public function grantRefreshToken(OAuthClient $client, array $params, Request $request): array
    {
        $plain = $this->string($params, 'refresh_token');
        if ($plain === null) {
            throw new OAuthException('invalid_request', 'refresh_token is required.');
        }

        $refresh = OAuthRefreshToken::query()->where('token_hash', self::hash($plain))->first();
        if ($refresh === null || $refresh->client_id !== $client->getKey()) {
            throw new OAuthException('invalid_grant', 'The refresh token is invalid.');
        }

        // A malformed request (a scope wider than the grant) does not consume the token.
        $scopes = $refresh->scopes;
        $asked = $this->string($params, 'scope');
        if ($asked !== null && $refresh->revoked_at === null) {
            $narrower = array_values(array_unique(preg_split('/\s+/', trim($asked), -1, PREG_SPLIT_NO_EMPTY) ?: []));
            if (array_diff($narrower, $refresh->scopes) !== []) {
                throw new OAuthException('invalid_scope', 'The scope exceeds the original grant.');
            }
            $scopes = $narrower;
        }

        $successor = (string) Str::uuid();
        $claimed = OAuthRefreshToken::query()->whereKey($refresh->getKey())->whereNull('revoked_at')->whereNull('replaced_by')
            ->toBase()->update(['revoked_at' => now(), 'replaced_by' => $successor, 'updated_at' => now()]);

        if ($claimed !== 1) {
            $refresh->refresh();

            // A rotated token shown again: it was copied. The whole family goes.
            if ($refresh->replaced_by !== null) {
                $this->revokeFamily($refresh->family_id, 'refresh_reused');
                $this->audit('oauth.refresh_reused', User::query()->find($refresh->user_id), ['client_id' => $client->getKey(), 'family_id' => $refresh->family_id, 'ip' => $request->ip()]);
            }

            throw new OAuthException('invalid_grant', 'The refresh token is invalid.');
        }

        if ($refresh->expires_at->isPast()) {
            throw new OAuthException('invalid_grant', 'The refresh token expired.');
        }

        $user = $this->activeUser($refresh->user_id);
        $scopes = $this->effectiveScopes($client, $scopes, $user);
        if ($scopes === []) {
            throw new OAuthException('invalid_grant', 'The grant no longer holds any scope.');
        }

        return $this->issue($client, $user, $scopes, $refresh->family_id, $successor)['response'];
    }

    /**
     * RFC 7009: revokes a refresh token (and with it its whole authorization)
     * or an access token of the authenticated client. Unknown tokens are ignored.
     */
    public function revokeToken(OAuthClient $client, string $token): void
    {
        if (str_starts_with($token, AccessTokens::OAUTH_PREFIX)) {
            $access = AccessToken::query()->where('token_hash', AccessTokens::hash($token))->where('oauth_client_id', $client->getKey())->first();
            if ($access !== null) {
                $this->tokens->revoke($access);
                $this->audit('oauth.token_revoked', User::query()->find($access->user_id), ['client_id' => $client->getKey(), 'kind' => 'access']);
            }

            return;
        }

        $refresh = OAuthRefreshToken::query()->where('token_hash', self::hash($token))->where('client_id', $client->getKey())->first();
        if ($refresh !== null) {
            $this->revokeFamily($refresh->family_id, 'token_revoked');
            $this->audit('oauth.token_revoked', User::query()->find($refresh->user_id), ['client_id' => $client->getKey(), 'kind' => 'refresh']);
        }
    }

    /**
     * Revokes every refresh and access token a user gave to one application.
     *
     * @return int the number of tokens revoked
     */
    public function revokeGrant(User $user, OAuthClient $client, string $reason): int
    {
        return Rls::asService(function () use ($user, $client, $reason): int {
            $refresh = OAuthRefreshToken::query()->where('user_id', $user->getKey())->where('client_id', $client->getKey())->whereNull('revoked_at')
                ->toBase()->update(['revoked_at' => now(), 'updated_at' => now()]);

            $access = AccessToken::query()->where('user_id', $user->getKey())->where('oauth_client_id', $client->getKey())->whereNull('revoked_at')
                ->toBase()->update(['revoked_at' => now(), 'revoked_reason' => $reason, 'revoked_by' => $user->getKey(), 'updated_at' => now()]);

            // A code still waiting to be exchanged goes too.
            OAuthAuthCode::query()->where('user_id', $user->getKey())->where('client_id', $client->getKey())->whereNull('used_at')
                ->toBase()->update(['used_at' => now()]);

            return $refresh + $access;
        });
    }

    /**
     * Revokes a client and everything it was ever given, for every user.
     */
    public function revokeClient(OAuthClient $client, ?int $by): void
    {
        Rls::asService(function () use ($client, $by): void {
            $client->forceFill(['revoked_at' => $client->revoked_at ?? now()])->save();

            OAuthRefreshToken::query()->where('client_id', $client->getKey())->whereNull('revoked_at')
                ->toBase()->update(['revoked_at' => now(), 'updated_at' => now()]);

            AccessToken::query()->where('oauth_client_id', $client->getKey())->whereNull('revoked_at')
                ->toBase()->update(['revoked_at' => now(), 'revoked_reason' => 'client_revoked', 'revoked_by' => $by, 'updated_at' => now()]);
        });
    }

    /**
     * Revokes the refresh tokens of a family and the access tokens they gave.
     */
    public function revokeFamily(string $familyId, string $reason, ?string $accessTokenId = null): void
    {
        Rls::asService(function () use ($familyId, $reason, $accessTokenId): void {
            $ids = OAuthRefreshToken::query()->where('family_id', $familyId)->pluck('access_token_id')->filter()->all();
            if ($accessTokenId !== null) {
                $ids[] = $accessTokenId;
            }

            OAuthRefreshToken::query()->where('family_id', $familyId)->whereNull('revoked_at')
                ->toBase()->update(['revoked_at' => now(), 'updated_at' => now()]);

            if ($ids !== []) {
                AccessToken::query()->whereIn('id', $ids)->whereNull('revoked_at')
                    ->toBase()->update(['revoked_at' => now(), 'revoked_reason' => $reason, 'updated_at' => now()]);
            }
        });
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    public function audit(string $event, ?User $user, array $properties = []): void
    {
        $activity = activity('security')->event($event);

        if ($user !== null) {
            $activity->causedBy($user)->performedOn($user);
        }

        $activity->withProperties($properties)->log(str_replace(['oauth.', '_'], ['oauth ', ' '], $event));
    }

    /**
     * @param  list<string>  $scopes
     * @return array{response: array<string, mixed>, access_token_id: string}
     */
    private function issue(OAuthClient $client, User $user, array $scopes, string $familyId, ?string $refreshId): array
    {
        $ttl = max(60, (int) config('oauth.access_token_ttl', 3600));
        $access = $this->tokens->createForOAuth($user, $client, $scopes, now()->addSeconds($ttl));

        $refreshPlain = self::REFRESH_PREFIX.Str::random(48);
        OAuthRefreshToken::query()->create([
            'id' => $refreshId ?? (string) Str::uuid(),
            'token_hash' => self::hash($refreshPlain),
            'client_id' => $client->getKey(),
            'user_id' => $user->getKey(),
            'scopes' => $scopes,
            'family_id' => $familyId,
            'access_token_id' => $access['token']->getKey(),
            'expires_at' => now()->addDays(max(1, (int) config('oauth.refresh_token_days', 30))),
        ]);

        return [
            'response' => [
                'access_token' => $access['plain'],
                'token_type' => 'Bearer',
                'expires_in' => $ttl,
                'refresh_token' => $refreshPlain,
                'scope' => implode(' ', $scopes),
            ],
            'access_token_id' => (string) $access['token']->getKey(),
        ];
    }

    /**
     * @throws OAuthException
     */
    private function activeUser(int $id): User
    {
        $user = User::query()->find($id);

        if (! $user instanceof User || $user->isBlocked()) {
            throw new OAuthException('invalid_grant', 'The account can no longer be used.');
        }

        return $user;
    }

    private static function s256(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function string(array $params, string $key): ?string
    {
        $value = $params[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
