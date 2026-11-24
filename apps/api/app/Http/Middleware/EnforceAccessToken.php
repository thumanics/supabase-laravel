<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\AccessToken;
use App\Models\User;
use App\Services\OAuth\OAuthMetadata;
use App\Services\Tokens\AccessTokenEmbeds;
use App\Services\Tokens\AccessTokens;
use App\Services\Tokens\AccessTokenScopes;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Personal access tokens (`Authorization: Bearer sl_pat_…`), appended to the
 * `api` group so it sees every brick's routes (Data API, storage, GraphQL,
 * sync, realtime, payments, studio...) before their own middleware.
 *
 * It validates the token (known, not revoked, not expired, owner still there
 * and not blocked, address allowed), applies the per-token rate limit, maps the
 * route to the scope it needs (AccessTokenScopes) and refuses with 403
 * `insufficient_scope` when the token lacks it, is restricted to other tables
 * or buckets (embedded relations of the Data API included; GraphQL, sync and
 * the unbounded calls are refused to a token restricted to tables), holds an
 * administrator scope its owner no longer deserves, or targets a route that no
 * token reaches (AccessTokenScopes::neverWithToken).
 * A route that is not mapped refuses every token (deny by default).
 * Then it hands the token to the `access-token` guard (request attribute),
 * which makes the owner the authenticated user: RLS and every policy answer for
 * the owner, so a token never goes beyond its owner's rights.
 */
class EnforceAccessToken
{
    public const ATTRIBUTE = 'access_token';

    public function __construct(
        private readonly AccessTokens $tokens,
        private readonly AccessTokenEmbeds $embeds,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $bearer = $request->bearerToken();

        if (! AccessTokens::looksLikeToken($bearer)) {
            return $next($request);
        }

        $token = $this->tokens->find((string) $bearer);

        if ($token === null || $token->isRevoked()) {
            return $this->unauthorized($request, 'invalid_token');
        }
        if ($token->isExpired()) {
            return $this->unauthorized($request, 'token_expired', 'invalid_token');
        }

        $owner = $token->owner;
        if (! $owner instanceof User) {
            return $this->unauthorized($request, 'invalid_token');
        }
        if ($owner->isBlocked()) {
            return $this->refuse('user_blocked', 403, null, ['is_blocked' => true]);
        }

        if (! $this->tokens->ipAllowed($token, $request->ip())) {
            return $this->refuse('ip_not_allowed', 403);
        }

        $key = 'access-token:'.$token->id;
        $limit = max(1, (int) config('access-tokens.rate_limit', 120));
        if (RateLimiter::tooManyAttempts($key, $limit)) {
            return $this->refuse('rate_limited', 429)->header('Retry-After', (string) RateLimiter::availableIn($key));
        }
        RateLimiter::hit($key, 60);

        if ($this->suspiciousPath($request)) {
            return $this->refuse('insufficient_scope', 403);
        }

        if (AccessTokenScopes::neverWithToken($request)) {
            return $this->refuse('insufficient_scope', 403);
        }

        $needs = AccessTokenScopes::required($request);

        // Deny by default: a token only reaches the routes AccessTokenScopes maps.
        if ($needs === null) {
            return $this->refuse('insufficient_scope', 403);
        }

        $denied = $this->denied($request, $token, $owner, $needs);
        if ($denied !== null) {
            return $this->refuse('insufficient_scope', 403, $denied);
        }

        $this->touch($token, $request->ip());
        $request->attributes->set(self::ATTRIBUTE, $token);

        return $next($request);
    }

    /**
     * @param  array{scope: string, table: ?string, buckets: list<string>, unscoped: bool}  $needs
     */
    private function denied(Request $request, AccessToken $token, User $owner, array $needs): ?string
    {
        $scope = $needs['scope'];

        if ($scope === AccessTokenScopes::ANY) {
            return null;
        }

        if (! $token->can($scope)) {
            return $scope;
        }

        if (in_array($scope, AccessTokenScopes::ADMIN_ONLY, true) && ! $owner->hasRole('admin')) {
            return $scope;
        }

        $tableScoped = in_array($scope, [AccessTokenScopes::REST_READ, AccessTokenScopes::REST_WRITE, AccessTokenScopes::GRAPHQL, AccessTokenScopes::SYNC], true);
        if ($tableScoped && $token->tables !== null && $token->tables !== []
            && ($needs['unscoped'] || $needs['table'] === null || ! in_array($needs['table'], $token->tables, true))) {
            return $scope;
        }

        if ($tableScoped && $token->tables !== null && $token->tables !== [] && ! $this->embeds->staysWithin($request, (string) $needs['table'], $token->tables)) {
            return $scope;
        }

        $bucketScoped = in_array($scope, AccessTokenScopes::BUCKET_SCOPES, true);
        if ($bucketScoped && $token->buckets !== null && $token->buckets !== []
            && ($needs['unscoped'] || $needs['buckets'] === [] || array_diff($needs['buckets'], $token->buckets) !== [])) {
            return $scope;
        }

        return null;
    }

    /**
     * A path that still hides a dot segment, a slash or a second encoding layer
     * is refused whatever the route: tokens only use the plain form.
     */
    private function suspiciousPath(Request $request): bool
    {
        $raw = (string) parse_url($request->getRequestUri(), PHP_URL_PATH);
        $decoded = rawurldecode($raw);

        return preg_match('/%(2e|2f|5c|25|00)/i', $raw) === 1
            || str_contains($raw, '//')
            || str_contains($decoded, '..')
            || str_contains($decoded, chr(92))
            || str_contains($decoded, chr(0));
    }

    private function touch(AccessToken $token, ?string $ip): void
    {
        $every = (int) config('access-tokens.touch_every', 60);

        if ($token->last_used_at !== null && $token->last_used_ip === $ip && $token->last_used_at->diffInSeconds(now(), true) < $every) {
            return;
        }

        AccessToken::query()->whereKey($token->id)->toBase()->update(['last_used_at' => now(), 'last_used_ip' => $ip]);
    }

    /**
     * A 401; on the MCP endpoint it points the client at the protected resource
     * metadata (RFC 9728), so an OAuth client can start the authorization flow.
     */
    private function unauthorized(Request $request, string $error, ?string $challengeError = null): JsonResponse
    {
        $response = $this->refuse($error, 401);

        if ($request->is('api/mcp')) {
            $response->header('WWW-Authenticate', OAuthMetadata::challenge($request, $challengeError ?? $error));
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function refuse(string $error, int $status, ?string $scope = null, array $extra = []): JsonResponse
    {
        return new JsonResponse(array_filter($extra + [
            'message' => __('vault.pat_'.$error),
            'error' => $error,
            'required_scope' => $scope,
            'code' => $status === 401 ? 'PGRST301' : ($status === 429 ? 'PGRST429' : '42501'),
            'details' => '',
            'hint' => '',
        ], static fn (mixed $v): bool => $v !== null), $status);
    }
}
