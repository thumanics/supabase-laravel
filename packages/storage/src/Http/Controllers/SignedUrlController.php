<?php

namespace SupabaseLaravel\Storage\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use SupabaseLaravel\Storage\Exceptions\StorageException;
use SupabaseLaravel\Storage\Http\Requests\SignRequest;
use SupabaseLaravel\Storage\Image\TransformOptions;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\Support\IncomingContent;
use SupabaseLaravel\Storage\Support\ObjectResponder;
use SupabaseLaravel\Storage\Support\ObjectStore;
use SupabaseLaravel\Storage\Support\PathGuard;
use SupabaseLaravel\Storage\Support\UrlSigner;
use Symfony\Component\HttpFoundation\Response;

/**
 * Signed download URLs (/object/sign/...) and signed upload URLs
 * (/object/upload/sign/...). Only someone allowed to read (resp. write) the
 * object can mint a token; the token alone then grants that single access
 * until it expires.
 */
class SignedUrlController extends Controller
{
    public function __construct(
        private readonly ObjectStore $store,
        private readonly ObjectResponder $responder,
        private readonly UrlSigner $signer,
    ) {}

    /**
     * POST /object/sign/{bucket}/{path} {expiresIn, transform?} -> {signedURL}.
     */
    public function sign(SignRequest $request, string $bucket, string $path): JsonResponse
    {
        $model = $this->store->bucket($bucket);
        $object = $this->store->readable($model, $path, $request->user());

        $transform = $request->validated('transform');
        $claims = [];

        if (is_array($transform) && $transform !== []) {
            $claims['transform'] = TransformOptions::fromArray($transform)->toArray();
        }

        return response()->json([
            'signedURL' => $this->signedPath($model, $object->name, (int) $request->validated('expiresIn'), $claims),
        ]);
    }

    /**
     * POST /object/sign/{bucket} {expiresIn, paths} -> [{error, path, signedURL}].
     */
    public function signMany(SignRequest $request, string $bucket): JsonResponse
    {
        $model = $this->store->bucket($bucket);
        $expiresIn = (int) $request->validated('expiresIn');

        $results = [];

        foreach ((array) $request->validated('paths') as $path) {
            $path = (string) $path;

            try {
                $object = $this->store->readable($model, $path, $request->user());
                $results[] = ['error' => null, 'path' => $path, 'signedURL' => $this->signedPath($model, $object->name, $expiresIn)];
            } catch (StorageException) {
                $results[] = ['error' => 'Either the object does not exist or you do not have access to it', 'path' => $path, 'signedURL' => null];
            }
        }

        return response()->json($results);
    }

    /**
     * GET /object/sign/{bucket}/{path}?token=... (no authentication).
     */
    public function download(Request $request, string $bucket, string $path): Response
    {
        PathGuard::bucketId($bucket);
        PathGuard::objectName($path);

        $claims = $this->signer->verify($request->query('token'), $bucket, $path);

        if (($claims['upload'] ?? false) === true) {
            throw StorageException::invalidSignature('This token is an upload token');
        }

        $object = $this->store->find($this->store->bucket($bucket), $path);

        if ($object === null) {
            throw StorageException::objectNotFound();
        }

        $transform = is_array($claims['transform'] ?? null) ? TransformOptions::fromArray($claims['transform']) : null;

        return $this->responder->respond($request, $object, false, $transform);
    }

    /**
     * POST /object/upload/sign/{bucket}/{path} (x-upsert) -> {url, token}.
     */
    public function createUploadUrl(Request $request, string $bucket, string $path): JsonResponse
    {
        $user = $request->user();
        $model = $this->store->visibleBucket($bucket, $user);
        $upsert = strtolower((string) $request->headers->get('x-upsert')) === 'true';

        $this->store->assertCanWrite($model, PathGuard::objectName($path), $user, $upsert);

        $token = $this->signer->sign($model->id, $path, (int) config('supabase-storage.signed_upload_url_ttl', 7200), [
            'upload' => true,
            'owner' => (string) $user?->getAuthIdentifier(),
            'service' => $user === null,
            'upsert' => $upsert,
        ]);

        return response()->json([
            'url' => '/object/upload/sign/'.$model->id.'/'.$this->encodePath($path).'?token='.$token,
            'token' => $token,
        ]);
    }

    /**
     * PUT /object/upload/sign/{bucket}/{path}?token=... (no authentication):
     * the object is written on behalf of the user who signed the URL, or of
     * the service when the service signed it (`service` claim).
     */
    public function upload(Request $request, string $bucket, string $path): JsonResponse
    {
        PathGuard::bucketId($bucket);
        PathGuard::objectName($path);

        $claims = $this->signer->verify($request->query('token'), $bucket, $path);

        if (($claims['upload'] ?? false) !== true) {
            throw StorageException::invalidSignature('This token is not an upload token');
        }

        $service = ($claims['service'] ?? false) === true;
        $owner = $service ? null : $this->resolveOwner((string) ($claims['owner'] ?? ''));
        $upsert = (bool) ($claims['upsert'] ?? false);

        // No session here: the write runs as the signer (RLS mode), so the
        // bucket and object policies are checked again for them, not bypassed.
        // A URL signed by the service (secret key, no user) writes as the
        // service, without an owner, as Supabase's service key does.
        $write = function () use ($request, $bucket, $path, $owner, $upsert): array {
            $model = $this->store->visibleBucket($bucket, $owner);
            $this->store->assertCanWrite($model, $path, $owner, $upsert);

            $content = IncomingContent::fromRequest($request, $model->effectiveSizeLimit());

            try {
                return [$model, $this->store->store($model, $path, $content->path, $owner, $upsert, $content->cacheControl, $content->declaredMimeType, $content->userMetadata)];
            } finally {
                $content->cleanup();
            }
        };

        /** @var array{0: Bucket, 1: StorageObject} $written */
        $written = $owner === null
            ? $this->store->context()->asService($write)
            : $this->store->context()->asUser($owner, $write);
        [$model, $object] = $written;

        return response()->json([
            'Id' => $object->id,
            'Key' => $model->id.'/'.$object->name,
        ]);
    }

    /**
     * @param  array<string, mixed>  $claims
     */
    private function signedPath(Bucket $bucket, string $name, int $expiresIn, array $claims = []): string
    {
        $token = $this->signer->sign($bucket->id, $name, $expiresIn, $claims);
        $route = isset($claims['transform']) ? '/render/image/sign/' : '/object/sign/';

        return $route.$bucket->id.'/'.$this->encodePath($name).'?token='.$token;
    }

    private function encodePath(string $path): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /**
     * The signer, loaded again when the URL is used: a token does not
     * outlive the account. A signer deleted or no longer active (blocked)
     * since the signature cannot write any more.
     */
    private function resolveOwner(string $ownerId): Authenticatable
    {
        $provider = Auth::createUserProvider((string) config('supabase-storage.user_provider', 'users'));
        $owner = $ownerId !== '' ? $provider?->retrieveById($ownerId) : null;

        if (! $owner instanceof Authenticatable) {
            throw StorageException::invalidSignature('The user who signed this URL no longer exists');
        }

        if (! $this->isActive($owner)) {
            throw StorageException::forbidden('The user who signed this URL can no longer upload');
        }

        return $owner;
    }

    /**
     * Account state read from the user model when it exposes one: apps/api
     * `isBlocked()`, or an `isActive()` method. A model with neither is
     * taken as active.
     */
    private function isActive(Authenticatable $user): bool
    {
        if (method_exists($user, 'isBlocked') && (bool) $user->isBlocked()) {
            return false;
        }

        return ! method_exists($user, 'isActive') || (bool) $user->isActive();
    }
}
