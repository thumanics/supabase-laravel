<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Models\StorageS3Key;
use App\Services\Storage\VaultS3Credentials;
use App\Services\Vault\Vault;
use App\Services\Vault\VaultException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use SupabaseLaravel\Storage\Models\Bucket;

/**
 * Studio > Stockage > Accès S3 (administrators, never with a token).
 *
 * - GET    /api/studio/storage/s3-keys        the keys (never a secret), the endpoint and the buckets
 * - POST   /api/studio/storage/s3-keys        {name, buckets, read_only, expires_at?} -> the key and its secret, ONCE
 * - DELETE /api/studio/storage/s3-keys/{id}   revokes the key and destroys its secret
 *
 * An S3 key acts as the service inside its buckets: it does not go
 * through the row policies of the objects. The secret is made here, kept
 * in the vault and returned once; creating and revoking need a recent
 * authentication and are logged without the secret.
 */
class StorageS3KeysController extends Controller
{
    public function __construct(private readonly Vault $vault) {}

    public function index(Request $request): JsonResponse
    {
        return new JsonResponse(['data' => [
            'keys' => StorageS3Key::query()->orderByDesc('id')->get()->map(fn (StorageS3Key $key): array => $this->present($key))->all(),
            'meta' => [
                'enabled' => (bool) config('supabase-storage.s3.enabled', true),
                'endpoint' => $request->getSchemeAndHttpHost().'/'.trim((string) config('supabase-storage.routes.prefix', 'storage/v1'), '/').'/s3',
                'region' => (string) config('supabase-storage.s3.region', 'us-east-1'),
                'buckets' => Bucket::query()->orderBy('id')->pluck('id')->all(),
            ],
        ]]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'buckets' => ['required', 'array', 'min:1', 'max:100'],
            'buckets.*' => ['required', 'string', 'distinct', Rule::exists('storage_buckets', 'id')],
            'read_only' => ['required', 'boolean'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);

        $accessKeyId = 'SL'.strtoupper(Str::random(18));
        $secret = Str::random(40);
        $user = $request->user()?->getAuthIdentifier();

        try {
            $this->vault->put(
                VaultS3Credentials::secretName($accessKeyId),
                $secret,
                'Secret of the S3 access key '.$accessKeyId.' (storage).',
                is_numeric($user) ? (int) $user : null,
                is_numeric($user) ? (string) $user : 'system',
            );
        } catch (VaultException) {
            throw ValidationException::withMessages(['name' => __('studio.storage_s3_vault_unavailable')]);
        }

        $key = StorageS3Key::query()->create([
            'access_key_id' => $accessKeyId,
            'name' => trim((string) $data['name']),
            'buckets' => array_values($data['buckets']),
            'read_only' => (bool) $data['read_only'],
            'expires_at' => $data['expires_at'] ?? null,
            'created_by' => is_numeric($user) ? (int) $user : null,
        ]);

        $this->record($request, 'storage_s3_key.created', $key);

        // The only time the secret leaves the server.
        return new JsonResponse(['data' => $this->present($key) + ['secret_access_key' => $secret]], 201);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $key = StorageS3Key::query()->findOrFail($id);

        if ($key->revoked_at === null) {
            $key->forceFill(['revoked_at' => now()])->save();
        }

        // Revoked for good: the secret is destroyed, not kept for later.
        $this->vault->forget(VaultS3Credentials::secretName($key->access_key_id), VaultS3Credentials::COMPONENT);
        $this->vault->forgetCache();

        $this->record($request, 'storage_s3_key.revoked', $key);

        return new JsonResponse(['data' => $this->present($key)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(StorageS3Key $key): array
    {
        return [
            'id' => $key->id,
            'name' => $key->name,
            'access_key_id' => $key->access_key_id,
            'buckets' => $key->buckets,
            'read_only' => $key->read_only,
            'status' => $key->status(),
            'expires_at' => $key->expires_at?->toIso8601String(),
            'revoked_at' => $key->revoked_at?->toIso8601String(),
            'last_used_at' => $key->last_used_at?->toIso8601String(),
            'created_at' => $key->created_at?->toIso8601String(),
        ];
    }

    private function record(Request $request, string $event, StorageS3Key $key): void
    {
        activity('security')
            ->causedBy($request->user())
            ->event($event)
            ->withProperties([
                'access_key_id' => $key->access_key_id,
                'name' => $key->name,
                'buckets' => $key->buckets,
                'read_only' => $key->read_only,
                'expires_at' => $key->expires_at?->toIso8601String(),
                'ip' => $request->ip(),
            ])
            ->log('studio storage s3');
    }
}
