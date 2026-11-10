<?php

namespace SupabaseLaravel\Storage\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Storage\Exceptions\StorageException;
use SupabaseLaravel\Storage\Http\Requests\DeleteObjectsRequest;
use SupabaseLaravel\Storage\Http\Requests\ListObjectsRequest;
use SupabaseLaravel\Storage\Http\Requests\TransferObjectRequest;
use SupabaseLaravel\Storage\Image\TransformOptions;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\Support\IncomingContent;
use SupabaseLaravel\Storage\Support\ObjectResponder;
use SupabaseLaravel\Storage\Support\ObjectStore;
use SupabaseLaravel\Storage\Support\PathGuard;
use Symfony\Component\HttpFoundation\Response;

/**
 * /storage/v1/object/...: upload, download, info, list, move, copy, delete.
 */
class ObjectController extends Controller
{
    public function __construct(
        private readonly ObjectStore $store,
        private readonly ObjectResponder $responder,
    ) {}

    /**
     * POST /object/{bucket}/{path} (x-upsert: true to overwrite).
     */
    public function upload(Request $request, string $bucket, string $path): JsonResponse
    {
        return $this->write($request, $bucket, $path, $this->upsertHeader($request), false);
    }

    /**
     * PUT /object/{bucket}/{path}: replace an existing object.
     */
    public function update(Request $request, string $bucket, string $path): JsonResponse
    {
        return $this->write($request, $bucket, $path, true, true);
    }

    /**
     * GET /object/{bucket}/{path} and /object/authenticated/{bucket}/{path}.
     */
    public function download(Request $request, string $bucket, string $path): Response
    {
        $model = $this->store->bucket($bucket);
        $object = $this->store->readable($model, $path, $request->user());

        return $this->responder->respond($request, $object, false, TransformOptions::fromRequest($request));
    }

    /**
     * GET /object/public/{bucket}/{path}: no authentication, public buckets only.
     */
    public function downloadPublic(Request $request, string $bucket, string $path): Response
    {
        $object = $this->publicObject($bucket, $path);

        return $this->responder->respond($request, $object, true, TransformOptions::fromRequest($request));
    }

    /**
     * GET /render/image/authenticated/{bucket}/{path}.
     */
    public function render(Request $request, string $bucket, string $path): Response
    {
        $model = $this->store->bucket($bucket);
        $object = $this->store->readable($model, $path, $request->user());

        return $this->responder->respond($request, $object, false, TransformOptions::fromRequest($request, true));
    }

    /**
     * GET /render/image/public/{bucket}/{path}.
     */
    public function renderPublic(Request $request, string $bucket, string $path): Response
    {
        return $this->responder->respond($request, $this->publicObject($bucket, $path), true, TransformOptions::fromRequest($request, true));
    }

    /**
     * GET /object/info/{bucket}/{path} and /object/info/authenticated/{bucket}/{path}.
     */
    public function info(Request $request, string $bucket, string $path): JsonResponse
    {
        $object = $this->store->readable($this->store->bucket($bucket), $path, $request->user());

        return response()->json($object->toApi(true));
    }

    /**
     * GET /object/info/public/{bucket}/{path}.
     */
    public function infoPublic(string $bucket, string $path): JsonResponse
    {
        return response()->json($this->publicObject($bucket, $path)->toApi(true));
    }

    /**
     * DELETE /object/{bucket}/{path}.
     */
    public function destroy(Request $request, string $bucket, string $path): JsonResponse
    {
        $object = $this->store->readable($this->store->bucket($bucket), $path, $request->user());

        if (! $this->store->authorizer()->canDeleteObject($request->user(), $object)) {
            throw StorageException::forbidden('You are not allowed to delete this object');
        }

        // Under RLS the DELETE itself may still skip the row (policy).
        if ($this->store->delete(collect([$object]))->isEmpty()) {
            throw StorageException::forbidden('You are not allowed to delete this object');
        }

        return response()->json(['message' => 'Successfully deleted']);
    }

    /**
     * DELETE /object/{bucket} {prefixes: [...]}: deletes the named objects the
     * user may delete and returns them (others are silently skipped, as RLS
     * would do).
     */
    public function destroyMany(DeleteObjectsRequest $request, string $bucket): JsonResponse
    {
        $model = $this->store->bucket($bucket);
        $names = array_values(array_unique(array_map(
            static fn (mixed $name): string => PathGuard::objectName((string) $name),
            (array) $request->validated('prefixes'),
        )));

        $objects = StorageObject::query()
            ->where('bucket_id', $model->id)
            ->whereIn('name', $names)
            ->get()
            ->each(fn (StorageObject $object) => $object->setRelation('bucket', $model))
            ->filter(fn (StorageObject $object): bool => $this->store->authorizer()->canDeleteObject($request->user(), $object))
            ->values();

        $deleted = $this->store->delete($objects);

        return response()->json($deleted->map(fn (StorageObject $object): array => $object->toApi(true))->all());
    }

    /**
     * POST /object/list/{bucket}: one folder level, folders first-class
     * entries with a null id (Supabase layout). A bucket the caller cannot
     * see answers 404 like a missing one (Supabase answers an empty list:
     * here a hidden bucket and a missing one are not told apart).
     */
    public function list(ListObjectsRequest $request, string $bucket): JsonResponse
    {
        $user = $request->user();
        $model = $this->store->visibleBucket($bucket, $user);
        $prefix = PathGuard::prefix($request->validated('prefix'));
        $start = mb_strlen($prefix) + 1;

        $base = $this->store->authorizer()->scopeReadableObjects(
            StorageObject::query()->where('bucket_id', $model->id),
            $user,
            $model,
        );

        if ($prefix !== '') {
            $base->where('name', 'like', $this->escapeLike($prefix).'%');
        }

        $folders = (clone $base)->toBase()
            ->selectRaw("split_part(substr(name, ?), '/', 1) as name, null::uuid as id, null::text as owner_id, null::timestamp as created_at, null::timestamp as updated_at, null::timestamp as last_accessed_at, null::jsonb as metadata", [$start])
            ->whereRaw("strpos(substr(name, ?), '/') > 0", [$start])
            ->groupByRaw('1');

        $files = (clone $base)->toBase()
            ->selectRaw('substr(name, ?) as name, id, owner_id, created_at, updated_at, last_accessed_at, metadata', [$start])
            ->whereRaw("strpos(substr(name, ?), '/') = 0", [$start]);

        $column = (string) $request->input('sortBy.column', 'name');
        $order = strtolower((string) $request->input('sortBy.order', 'asc')) === 'desc' ? 'desc' : 'asc';
        $search = (string) $request->validated('search');

        $rows = DB::query()
            ->fromSub($folders->unionAll($files), 'entries')
            ->when($search !== '', fn ($query) => $query->where('name', 'ilike', $this->escapeLike($search).'%'))
            ->orderBy($column, $order)
            ->when($column !== 'name', fn ($query) => $query->orderBy('name'))
            ->limit((int) $request->validated('limit', 100))
            ->offset((int) $request->validated('offset', 0))
            ->get();

        // `owner` is not in the Supabase list shape; the Studio explorer shows
        // it. Only an administrator learns who owns somebody else's object
        // (a public bucket lists the objects of other users).
        $seesOwners = $this->store->authorizer()->canManageBuckets($user);
        $userId = $user === null ? null : (string) $user->getAuthIdentifier();

        return response()->json($rows->map(fn (object $row): array => [
            'name' => $row->name,
            'id' => $row->id,
            'owner' => $seesOwners || ($row->owner_id !== null && (string) $row->owner_id === $userId) ? $row->owner_id : null,
            'updated_at' => $this->isoDate($row->updated_at),
            'created_at' => $this->isoDate($row->created_at),
            'last_accessed_at' => $this->isoDate($row->last_accessed_at),
            'metadata' => $row->metadata === null ? null : json_decode((string) $row->metadata, true),
        ])->all());
    }

    /**
     * POST /object/move {bucketId, sourceKey, destinationKey, destinationBucket?}.
     */
    public function move(TransferObjectRequest $request): JsonResponse
    {
        [$source, $destinationBucket, $destinationKey] = $this->transferParties($request);

        $this->store->move($source, $destinationBucket, $destinationKey, $request->user());

        return response()->json(['message' => 'Successfully moved']);
    }

    /**
     * POST /object/copy {bucketId, sourceKey, destinationKey, destinationBucket?}.
     */
    public function copy(TransferObjectRequest $request): JsonResponse
    {
        [$source, $destinationBucket, $destinationKey] = $this->transferParties($request);

        $copy = $this->store->copy($source, $destinationBucket, $destinationKey, $request->user(), $this->upsertHeader($request));

        return response()->json([
            'Id' => $copy->id,
            'Key' => $destinationBucket->id.'/'.$copy->name,
        ]);
    }

    private function write(Request $request, string $bucket, string $path, bool $upsert, bool $mustExist): JsonResponse
    {
        $user = $request->user();
        $model = $this->store->visibleBucket($bucket, $user);
        PathGuard::objectName($path);

        $this->store->assertCanWrite($model, $path, $user, $upsert, $mustExist);

        $content = IncomingContent::fromRequest($request, $model->effectiveSizeLimit());

        try {
            $object = $this->store->store(
                $model,
                $path,
                $content->path,
                $user,
                $upsert,
                $content->cacheControl,
                $content->declaredMimeType,
                $content->userMetadata,
                $mustExist,
            );
        } finally {
            $content->cleanup();
        }

        return response()->json([
            'Id' => $object->id,
            'Key' => $model->id.'/'.$object->name,
        ]);
    }

    /**
     * @return array{0: StorageObject, 1: Bucket, 2: string}
     */
    private function transferParties(TransferObjectRequest $request): array
    {
        $sourceBucket = $this->store->bucket((string) $request->validated('bucketId'));
        $source = $this->store->readable($sourceBucket, (string) $request->validated('sourceKey'), $request->user());

        // The destination is written: it must be a bucket the caller sees
        // (404 otherwise), the object policies then decide whether it takes
        // their writes (403).
        $destinationBucket = $this->store->visibleBucket(
            (string) ($request->validated('destinationBucket') ?: $sourceBucket->id),
            $request->user(),
        );

        return [$source, $destinationBucket, PathGuard::objectName((string) $request->validated('destinationKey'))];
    }

    private function publicObject(string $bucket, string $path): StorageObject
    {
        $model = $this->store->bucket($bucket);

        if (! $model->public) {
            throw StorageException::objectNotFound();
        }

        $object = $this->store->find($model, $path);

        if ($object === null) {
            throw StorageException::objectNotFound();
        }

        return $object;
    }

    private function upsertHeader(Request $request): bool
    {
        return strtolower((string) $request->headers->get('x-upsert')) === 'true';
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function isoDate(mixed $value): ?string
    {
        return $value === null ? null : Carbon::parse((string) $value)->toIso8601ZuluString();
    }
}
