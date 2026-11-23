<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\AccessToken;
use App\Models\OAuthClient;
use App\Models\User;
use App\Services\OAuth\OAuthRedirects;
use App\Services\OAuth\OAuthServer;
use App\Services\Tokens\AccessTokenScopes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Studio > Applications OAuth (administrators, never with a token).
 *
 * - GET    /api/studio/oauth/clients         the clients and the grants standing for each
 * - POST   /api/studio/oauth/clients         creates one (recent authentication); a confidential client's
 *                                            secret is returned once, only its SHA-256 is kept
 * - DELETE /api/studio/oauth/clients/{id}    revokes the client and every token it was given
 */
class OAuthClientsController extends Controller
{
    public function __construct(private readonly OAuthServer $server) {}

    public function index(): JsonResponse
    {
        $standing = AccessToken::query()->where('kind', 'oauth')->whereNull('revoked_at')->where('expires_at', '>', now())
            ->selectRaw('oauth_client_id, count(*) as total')->groupBy('oauth_client_id')->pluck('total', 'oauth_client_id');

        $clients = OAuthClient::query()->latest('created_at')->get()
            ->map(fn (OAuthClient $client): array => $this->present($client) + ['active_tokens' => (int) ($standing[$client->getKey()] ?? 0)])
            ->values();

        return new JsonResponse(['data' => ['clients' => $clients, 'scopes' => AccessTokenScopes::ALL]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'type' => ['nullable', Rule::in([OAuthClient::TYPE_PUBLIC, OAuthClient::TYPE_CONFIDENTIAL])],
            'redirect_uris' => ['required', 'array', 'min:1', 'max:10'],
            'redirect_uris.*' => ['required', 'string', fn (string $attribute, mixed $value, \Closure $fail) => OAuthRedirects::registrable($value) ? null : $fail(__('validation.url', ['attribute' => $attribute]))],
            'allowed_scopes' => ['required', 'array', 'min:1'],
            'allowed_scopes.*' => ['string', Rule::in(AccessTokenScopes::ALL)],
        ]);

        $confidential = ($data['type'] ?? OAuthClient::TYPE_CONFIDENTIAL) === OAuthClient::TYPE_CONFIDENTIAL;
        $secret = $confidential ? Str::random(48) : null;
        $actor = $request->user();

        $client = OAuthClient::query()->create([
            'name' => strip_tags($data['name']),
            'redirect_uris' => array_values(array_unique($data['redirect_uris'])),
            'type' => $confidential ? OAuthClient::TYPE_CONFIDENTIAL : OAuthClient::TYPE_PUBLIC,
            'secret_hash' => $secret !== null ? OAuthServer::hash($secret) : null,
            'created_by' => $actor instanceof User ? $actor->getKey() : null,
            'allowed_scopes' => array_values(array_unique($data['allowed_scopes'])),
        ]);

        $this->server->audit('oauth.client_created', $actor instanceof User ? $actor : null, ['client_id' => $client->getKey(), 'name' => $client->name, 'type' => $client->type, 'scopes' => $client->allowed_scopes, 'ip' => $request->ip()]);

        return (new JsonResponse(['data' => $this->present($client) + ['active_tokens' => 0] + ($secret !== null ? ['client_secret' => $secret] : [])], 201))->header('Cache-Control', 'no-store');
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $client = Str::isUuid($id) ? OAuthClient::query()->find($id) : null;
        if (! $client instanceof OAuthClient) {
            throw new NotFoundHttpException;
        }

        $actor = $request->user();
        $this->server->revokeClient($client, $actor instanceof User ? (int) $actor->getKey() : null);
        $this->server->audit('oauth.client_revoked', $actor instanceof User ? $actor : null, ['client_id' => $client->getKey(), 'name' => $client->name, 'ip' => $request->ip()]);

        return new JsonResponse(['data' => $this->present($client->refresh()) + ['active_tokens' => 0]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(OAuthClient $client): array
    {
        return [
            'id' => $client->getKey(),
            'name' => $client->name,
            'type' => $client->type,
            'dynamic' => $client->isDynamic(),
            'redirect_uris' => $client->redirect_uris,
            'allowed_scopes' => $client->allowed_scopes,
            'revoked' => $client->isRevoked(),
            'revoked_at' => $client->revoked_at?->toIso8601String(),
            'created_at' => $client->created_at?->toIso8601String(),
        ];
    }
}
