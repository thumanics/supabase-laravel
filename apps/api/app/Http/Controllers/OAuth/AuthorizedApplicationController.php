<?php

declare(strict_types=1);

namespace App\Http\Controllers\OAuth;

use App\Http\Controllers\Controller;
use App\Models\AccessToken;
use App\Models\OAuthClient;
use App\Models\OAuthRefreshToken;
use App\Models\User;
use App\Services\Impersonation\ImpersonationManager;
use App\Services\OAuth\OAuthServer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Settings > Sécurité > Applications autorisées: the OAuth applications that
 * hold a live grant of the account (a refresh token or an access token still
 * standing), and their revocation (refresh tokens and access tokens at once).
 *
 * - GET    /api/oauth/applications
 * - DELETE /api/oauth/applications/{client}
 */
class AuthorizedApplicationController extends Controller
{
    public function __construct(private readonly OAuthServer $server) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->owner($request);

        $refresh = OAuthRefreshToken::query()->where('user_id', $user->getKey())->whereNull('revoked_at')->where('expires_at', '>', now())->get();
        $access = AccessToken::query()->where('user_id', $user->getKey())->where('kind', 'oauth')->whereNull('revoked_at')->where('expires_at', '>', now())->get();

        $ids = $refresh->pluck('client_id')->merge($access->pluck('oauth_client_id'))->filter()->unique()->values();
        $clients = OAuthClient::query()->whereIn('id', $ids)->whereNull('revoked_at')->orderBy('name')->get();

        $data = $clients->map(function (OAuthClient $client) use ($refresh, $access): array {
            $mine = $refresh->where('client_id', $client->getKey());
            $tokens = $access->where('oauth_client_id', $client->getKey());

            return [
                'id' => $client->getKey(),
                'name' => $client->name,
                'dynamic' => $client->isDynamic(),
                'scopes' => $mine->pluck('scopes')->merge($tokens->pluck('scopes'))->flatten()->unique()->values()->all(),
                'authorized_at' => $mine->min('created_at')?->toIso8601String() ?? $tokens->min('created_at')?->toIso8601String(),
                'last_used_at' => $tokens->max('last_used_at')?->toIso8601String(),
            ];
        })->values();

        return new JsonResponse(['data' => $data]);
    }

    public function destroy(Request $request, string $client): JsonResponse
    {
        if (app(ImpersonationManager::class)->active()) {
            return new JsonResponse(['message' => __('vault.impersonation_forbidden'), 'error' => 'impersonation_forbidden'], 403);
        }

        $user = $this->owner($request);
        $model = Str::isUuid($client) ? OAuthClient::query()->find($client) : null;
        if (! $model instanceof OAuthClient) {
            throw new NotFoundHttpException;
        }

        $count = $this->server->revokeGrant($user, $model, 'app_revoked');
        $this->server->audit('oauth.application_revoked', $user, ['client_id' => $model->getKey(), 'client' => $model->name, 'tokens' => $count, 'ip' => $request->ip()]);

        return new JsonResponse(['data' => ['revoked' => $count]]);
    }

    private function owner(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : throw new NotFoundHttpException;
    }
}
