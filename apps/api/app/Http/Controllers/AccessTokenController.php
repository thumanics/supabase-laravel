<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AccessTokenRequest;
use App\Models\AccessToken;
use App\Models\User;
use App\Services\Impersonation\ImpersonationManager;
use App\Services\Tokens\AccessTokens;
use App\Services\Tokens\AccessTokenScopes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Scoped personal access tokens (`sl_pat_…`), managed by their owner with a
 * session or an ordinary access token (never with another personal access
 * token): Settings > Sécurité > Jetons d'accès, and by an administrator for a
 * user (Studio > Utilisateurs).
 *
 * - GET    /api/access-tokens                          own tokens
 * - GET    /api/access-tokens/scopes                   the scopes the caller may grant
 * - POST   /api/access-tokens                          creates one (recent authentication); the token is returned once
 * - DELETE /api/access-tokens/{id}                     revokes an own token
 * - GET    /api/users/{slug}/access-tokens             (admin) the tokens of a user
 * - DELETE /api/users/{slug}/access-tokens/{id}        (admin) revokes one
 *
 * The activity log keeps the name, scopes and token id, never the token.
 */
class AccessTokenController extends Controller
{
    public function __construct(private readonly AccessTokens $tokens) {}

    public function scopes(Request $request): JsonResponse
    {
        $isAdmin = (bool) $request->user()?->hasRole('admin');

        return new JsonResponse(['data' => [
            'scopes' => AccessTokenScopes::grantable($isAdmin),
            'max_days' => (int) config('access-tokens.max_days', 365),
            'rate_limit' => (int) config('access-tokens.rate_limit', 120),
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        return $this->list($this->owner($request));
    }

    public function store(AccessTokenRequest $request): JsonResponse
    {
        if ($refused = $this->refuseWhileImpersonating()) {
            return $refused;
        }

        $owner = $this->owner($request);

        if ($this->tokens->activeCount($owner) >= (int) config('access-tokens.max_per_user', 25)) {
            return new JsonResponse(['message' => __('validation.max.array', ['attribute' => 'tokens', 'max' => config('access-tokens.max_per_user')]), 'error' => 'too_many_tokens'], 422);
        }

        $created = $this->tokens->create(
            $owner,
            (string) $request->validated('name'),
            (array) $request->validated('scopes'),
            Carbon::parse((string) $request->validated('expires_at')),
            $request->validated('tables'),
            $request->validated('buckets'),
            $request->validated('ip_allowlist'),
        );

        activity('security')
            ->causedBy($owner)
            ->performedOn($owner)
            ->event('access_token.created')
            ->withProperties(['token_id' => $created['token']->id, 'name' => $created['token']->name, 'scopes' => $created['token']->scopes, 'expires_at' => $created['token']->expires_at->toIso8601String(), 'ip' => $request->ip()])
            ->log('access token created');

        $this->tokens->notifyCreated($owner, $created['token']);

        return (new JsonResponse(['data' => $this->present($created['token']) + ['token' => $created['plain']]], 201))->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        if ($refused = $this->refuseWhileImpersonating()) {
            return $refused;
        }

        $owner = $this->owner($request);
        $token = AccessToken::query()->where('user_id', $owner->getKey())->where('kind', 'personal')->whereKey($id)->first() ?? throw new NotFoundHttpException;

        $this->revoke($request, $token, $owner);

        return new JsonResponse(['data' => $this->present($token->refresh())]);
    }

    public function userIndex(string $slug): JsonResponse
    {
        return $this->list($this->user($slug));
    }

    public function userDestroy(Request $request, string $slug, string $id): JsonResponse
    {
        if ($refused = $this->refuseWhileImpersonating()) {
            return $refused;
        }

        $user = $this->user($slug);
        $token = AccessToken::query()->where('user_id', $user->getKey())->where('kind', 'personal')->whereKey($id)->first() ?? throw new NotFoundHttpException;

        $this->revoke($request, $token, $this->owner($request));

        return new JsonResponse(['data' => $this->present($token->refresh())]);
    }

    /**
     * An administrator who views the application as an account (ImpersonationManager)
     * may not create or revoke its tokens: a token would outlive the session.
     */
    private function refuseWhileImpersonating(): ?JsonResponse
    {
        if (! app(ImpersonationManager::class)->active()) {
            return null;
        }

        return new JsonResponse(['message' => __('vault.impersonation_forbidden'), 'error' => 'impersonation_forbidden'], 403);
    }

    private function revoke(Request $request, AccessToken $token, User $actor): void
    {
        $this->tokens->revoke($token, (int) $actor->getKey());

        activity('security')
            ->causedBy($actor)
            ->performedOn($token->owner)
            ->event('access_token.revoked')
            ->withProperties(['token_id' => $token->id, 'name' => $token->name, 'by_owner' => $actor->getKey() === $token->user_id, 'ip' => $request->ip()])
            ->log('access token revoked');
    }

    private function list(User $user): JsonResponse
    {
        $tokens = AccessToken::query()->where('user_id', $user->getKey())->where('kind', 'personal')->latest('created_at')->get();

        return new JsonResponse(['data' => $tokens->map(fn (AccessToken $token): array => $this->present($token))->values()]);
    }

    private function owner(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new NotFoundHttpException;
    }

    private function user(string $slug): User
    {
        return User::query()->where('slug', $slug)->first() ?? throw new NotFoundHttpException;
    }

    /**
     * @return array<string, mixed>
     */
    private function present(AccessToken $token): array
    {
        return [
            'id' => $token->id,
            'name' => $token->name,
            'prefix' => $token->prefix,
            'scopes' => $token->scopes,
            'tables' => $token->tables,
            'buckets' => $token->buckets,
            'ip_allowlist' => $token->ip_allowlist,
            'status' => $token->isRevoked() ? 'revoked' : ($token->isExpired() ? 'expired' : 'active'),
            'expires_at' => $token->expires_at->toIso8601String(),
            'last_used_at' => $token->last_used_at?->toIso8601String(),
            'last_used_ip' => $token->last_used_ip,
            'revoked_at' => $token->revoked_at?->toIso8601String(),
            'created_at' => $token->created_at?->toIso8601String(),
        ];
    }
}
