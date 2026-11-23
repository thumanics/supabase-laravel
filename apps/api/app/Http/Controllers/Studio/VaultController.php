<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\VaultSecretRequest;
use App\Models\VaultAccessLog;
use App\Models\VaultSecret;
use App\Models\VaultSecretVersion;
use App\Services\Vault\MasterKeys;
use App\Services\Vault\Vault;
use App\Services\Vault\VaultException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Studio > Coffre de secrets (administrators). No response carries a value,
 * except the reveal (POST .../reveal: recent authentication required, logged,
 * throttled), which the screen shows for a few seconds.
 *
 * - GET    /api/studio/vault                  the secrets (name, description, used by, version, last access), the keys
 * - POST   /api/studio/vault                  creates a secret
 * - PUT    /api/studio/vault/{name}           description and/or a new value (a new version)
 * - POST   /api/studio/vault/{name}/reveal    the value, once
 * - POST   /api/studio/vault/{name}/rotate    a new value, a new version
 * - POST   /api/studio/vault/{name}/rollback  a previous version becomes current again
 * - DELETE /api/studio/vault/{name}           refused while a component uses it
 * - GET    /api/studio/vault/{name}/log       the access log of the secret
 *
 * The activity log keeps the name and the version, never a value.
 */
class VaultController extends Controller
{
    public function __construct(private readonly Vault $vault, private readonly MasterKeys $keys) {}

    public function index(): JsonResponse
    {
        $secrets = VaultSecret::query()->orderBy('name')->get();
        $versions = VaultSecretVersion::query()->orderByDesc('version')->get(['secret_id', 'version', 'created_at'])->groupBy('secret_id');
        $current = $this->keys->current()['id'];

        $data = $secrets->map(fn (VaultSecret $secret): array => $this->present($secret, $versions[$secret->id] ?? collect()));

        return new JsonResponse(['data' => [
            'secrets' => $data->values(),
            'key' => [
                'id' => $current,
                'source' => config('vault.key') ? 'vault_key' : 'app_key',
                'stale' => $secrets->where('key_id', '!=', $current)->count() + VaultSecretVersion::query()->where('key_id', '!=', $current)->count(),
            ],
            'reveal_seconds' => (int) config('vault.reveal_seconds', 30),
        ]]);
    }

    public function store(VaultSecretRequest $request): JsonResponse
    {
        $name = (string) $request->validated('name');

        $secret = $this->guard(fn () => $this->vault->put($name, (string) $request->validated('value'), $request->validated('description'), $this->userId($request), 'studio'));
        $this->audit($request, 'vault.created', $secret);

        return new JsonResponse(['data' => $this->present($secret, collect())], 201);
    }

    public function update(VaultSecretRequest $request, string $name): JsonResponse
    {
        $secret = $this->find($name);
        $value = $request->validated('value');
        $description = $request->validated('description');

        if (is_string($value) && $value !== '') {
            $secret = $this->guard(fn () => $this->vault->put($name, $value, $description, $this->userId($request), 'studio', $request->has('description')));
            $this->audit($request, 'vault.updated', $secret);
        } elseif ($request->has('description')) {
            $secret->forceFill(['description' => $description, 'updated_by' => $this->userId($request)])->save();
            $this->audit($request, 'vault.described', $secret);
        }

        return new JsonResponse(['data' => $this->present($secret->refresh(), $this->versionsOf($secret))]);
    }

    public function reveal(Request $request, string $name): JsonResponse
    {
        $this->find($name);

        $value = $this->guard(fn () => $this->vault->reveal($name, (int) $this->userId($request), $request->ip()));
        $this->audit($request, 'vault.revealed', $this->find($name));

        return (new JsonResponse(['data' => ['name' => $name, 'value' => $value, 'expires_in' => (int) config('vault.reveal_seconds', 30)]]))
            ->header('Cache-Control', 'no-store');
    }

    public function rotate(VaultSecretRequest $request, string $name): JsonResponse
    {
        $this->find($name);

        $secret = $this->guard(fn () => $this->vault->rotate($name, (string) $request->validated('value'), $this->userId($request), $request->ip()));
        $this->audit($request, 'vault.rotated', $secret);

        return new JsonResponse(['data' => $this->present($secret, $this->versionsOf($secret))]);
    }

    public function rollback(VaultSecretRequest $request, string $name): JsonResponse
    {
        $this->find($name);

        $secret = $this->guard(fn () => $this->vault->rollback($name, (int) $request->validated('version'), $this->userId($request), $request->ip()));
        $this->audit($request, 'vault.rolled_back', $secret, ['restored_version' => (int) $request->validated('version')]);

        return new JsonResponse(['data' => $this->present($secret, $this->versionsOf($secret))]);
    }

    public function destroy(Request $request, string $name): JsonResponse
    {
        $secret = $this->find($name);

        $this->guard(fn () => $this->vault->delete($name, $this->userId($request), $request->ip()));
        $this->audit($request, 'vault.deleted', $secret);

        return new JsonResponse(['data' => ['deleted' => true]]);
    }

    public function accessLog(Request $request, string $name): JsonResponse
    {
        $secret = $this->find($name);

        $rows = VaultAccessLog::query()->where('secret_id', $secret->id)->latest('id')->limit(100)->get()
            ->map(static fn (VaultAccessLog $row): array => [
                'action' => $row->action,
                'actor_type' => $row->actor_type,
                'actor' => $row->actor,
                'at' => $row->created_at?->toIso8601String(),
            ]);

        return new JsonResponse(['data' => $rows->values()]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function audit(Request $request, string $event, VaultSecret $secret, array $extra = []): void
    {
        activity('studio')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties(['name' => $secret->name, 'version' => $secret->version, 'ip' => $request->ip()] + $extra)
            ->log('studio vault');
    }

    private function find(string $name): VaultSecret
    {
        return VaultSecret::query()->where('name', $name)->first() ?? throw new NotFoundHttpException;
    }

    private function userId(Request $request): ?int
    {
        $id = $request->user()?->getAuthIdentifier();

        return is_numeric($id) ? (int) $id : null;
    }

    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function guard(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (VaultException $e) {
            abort(response()->json([
                'message' => __('vault.'.$e->reason),
                'error' => $e->reason,
                'used_by' => $e->reason === 'in_use' ? $this->vault->usedBy((string) request()->route('name')) : null,
            ], $e->reason === 'in_use' ? 409 : ($e->reason === 'not_found' ? 404 : 422)));
        }
    }

    /**
     * @param  Collection<int, VaultSecretVersion>  $versions
     * @return array<string, mixed>
     */
    private function present(VaultSecret $secret, $versions): array
    {
        return [
            'name' => $secret->name,
            'description' => $secret->description,
            'used_by' => $this->vault->usedBy($secret->name),
            'version' => $secret->version,
            'versions' => $versions->map(static fn (VaultSecretVersion $v): array => ['version' => $v->version, 'created_at' => $v->created_at?->toIso8601String()])->values(),
            'created_at' => $secret->created_at?->toIso8601String(),
            'updated_at' => $secret->updated_at?->toIso8601String(),
            'last_accessed_at' => $secret->last_accessed_at?->toIso8601String(),
        ];
    }

    /**
     * @return Collection<int, VaultSecretVersion>
     */
    private function versionsOf(VaultSecret $secret)
    {
        return VaultSecretVersion::query()->where('secret_id', $secret->id)->orderByDesc('version')->get(['secret_id', 'version', 'created_at']);
    }
}
