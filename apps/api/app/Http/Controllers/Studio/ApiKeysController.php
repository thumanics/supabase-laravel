<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\ProjectApiKeyRequest;
use App\Models\Platform\ProjectApiKey;
use App\Platform\ProjectApiKeys;
use App\Projects\Project;
use App\Projects\ProjectContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * Studio > API keys (administrators, never with a token).
 *
 * - GET    /api/studio/api-keys        the keys of the project (never the key itself), the API and JWKS URLs
 * - POST   /api/studio/api-keys        {name, kind, expires_at?} -> the key, ONCE
 * - DELETE /api/studio/api-keys/{id}   revokes the key
 *
 * The keys belong to a project of the registry: in single mode (and on a
 * request that belongs to no project) there are none, the list is empty and
 * says why (`meta.available`, `meta.reason`) instead of failing. Creating and
 * revoking need a recent authentication and are logged without the key.
 */
class ApiKeysController extends Controller
{
    public function __construct(
        private readonly ProjectContext $context,
        private readonly ProjectApiKeys $keys,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $project = $this->project();
        $rows = $project === null
            ? []
            : ProjectApiKey::query()->where('project_id', $project->id)->orderByDesc('id')->get()
                ->map(fn (ProjectApiKey $key): array => $this->present($key))->all();

        $base = $request->getSchemeAndHttpHost();

        return new JsonResponse(['data' => [
            'keys' => $rows,
            'meta' => [
                'available' => $project !== null,
                'reason' => $project !== null ? null : ($this->context->isRegistry() ? 'no_project' : 'single_mode'),
                'project' => $project === null ? null : ['ref' => $project->ref, 'name' => $project->name],
                'api_url' => $base,
                'rest_url' => $base.'/'.trim((string) config('rest.prefix', 'rest/v1'), '/'),
                'jwks_url' => $base.'/'.trim((string) config('supabase-auth.routes.prefix', 'auth/v1'), '/').'/.well-known/jwks.json',
                'key_required' => config('projects.api_keys.required') === true,
            ],
        ]]);
    }

    public function store(ProjectApiKeyRequest $request): JsonResponse
    {
        $project = $this->project();

        if ($project === null) {
            return $this->unavailable();
        }

        $data = $request->validated();

        [$record, $key] = $this->keys->create(
            (int) $project->id,
            (string) $data['kind'],
            trim((string) $data['name']),
            isset($data['expires_at']) ? Carbon::parse((string) $data['expires_at']) : null,
        );

        $this->record($request, 'project_api_key.created', $record);

        // The only time the key leaves the server.
        return new JsonResponse(['data' => $this->present($record) + ['key' => $key]], 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $project = $this->project();

        if ($project === null) {
            return $this->unavailable();
        }

        $key = ProjectApiKey::query()->where('project_id', $project->id)->findOrFail($id);

        if ($key->revoked_at === null) {
            $this->keys->revoke($key);
            $this->record($request, 'project_api_key.revoked', $key);
        }

        return new JsonResponse(['data' => $this->present($key->refresh())]);
    }

    /**
     * The registered project the request is served for, null without one.
     */
    private function project(): ?Project
    {
        if (! $this->context->isRegistry()) {
            return null;
        }

        $project = $this->context->current();

        return $project->id === null ? null : $project;
    }

    private function unavailable(): JsonResponse
    {
        return new JsonResponse(['message' => __('studio.api_keys_unavailable'), 'code' => 'api_keys_unavailable'], 409);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(ProjectApiKey $key): array
    {
        return [
            'id' => $key->id,
            'name' => $key->name,
            'kind' => $key->kind,
            'prefix' => $key->prefix,
            'status' => $key->isRevoked() ? 'revoked' : ($key->isExpired() ? 'expired' : 'active'),
            'expires_at' => $key->expires_at?->toIso8601String(),
            'revoked_at' => $key->revoked_at?->toIso8601String(),
            'last_used_at' => $key->last_used_at?->toIso8601String(),
            'created_at' => $key->created_at?->toIso8601String(),
        ];
    }

    private function record(Request $request, string $event, ProjectApiKey $key): void
    {
        activity('security')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties([
                'prefix' => $key->prefix,
                'kind' => $key->kind,
                'name' => $key->name,
                'expires_at' => $key->expires_at?->toIso8601String(),
                'ip' => $request->ip(),
            ])
            ->log('studio api keys');
    }
}
