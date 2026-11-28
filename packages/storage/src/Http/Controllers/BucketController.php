<?php

namespace SupabaseLaravel\Storage\Http\Controllers;

use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use SupabaseLaravel\Storage\Exceptions\StorageException;
use SupabaseLaravel\Storage\Http\Requests\BucketRequest;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\Support\ObjectStore;

/**
 * /storage/v1/bucket: listing for signed-in users (visible buckets), every
 * write for storage admins only.
 */
class BucketController extends Controller
{
    public function __construct(private readonly ObjectStore $store) {}

    public function index(Request $request): JsonResponse
    {
        $query = $this->store->authorizer()->scopeVisibleBuckets(Bucket::query(), $request->user());

        return response()->json($query->orderBy('name')->get()->map(fn (Bucket $bucket): array => $bucket->toApi())->all());
    }

    public function show(Request $request, string $bucket): JsonResponse
    {
        return response()->json($this->store->visibleBucket($bucket, $request->user())->toApi());
    }

    public function store(BucketRequest $request): JsonResponse
    {
        $this->assertAdmin($request);

        $id = $request->bucketId();

        if (Bucket::query()->whereKey($id)->orWhere('name', $request->bucketName())->exists()) {
            throw StorageException::duplicate('The bucket already exists');
        }

        try {
            $bucket = new Bucket;
            $bucket->forceFill(array_merge([
                'id' => $id,
                'name' => $request->bucketName(),
                'owner_id' => $request->user() !== null ? (string) $request->user()->getAuthIdentifier() : null,
                'public' => false,
            ], $request->bucketAttributes()))->save();
        } catch (QueryException $e) {
            if ((string) $e->getCode() === '23505') {
                throw StorageException::duplicate('The bucket already exists');
            }

            throw $e;
        }

        return response()->json(['name' => $bucket->name]);
    }

    public function update(BucketRequest $request, string $bucket): JsonResponse
    {
        $this->assertAdmin($request);

        $model = $this->store->bucket($bucket);
        $model->forceFill($request->bucketAttributes())->save();

        return response()->json(['message' => 'Successfully updated']);
    }

    public function empty(Request $request, string $bucket): JsonResponse
    {
        $this->assertAdmin($request);

        $model = $this->store->bucket($bucket);

        StorageObject::query()->where('bucket_id', $model->id)->orderBy('id')
            ->chunkById(500, fn ($objects) => $this->store->delete($objects));

        return response()->json(['message' => 'Successfully emptied']);
    }

    public function destroy(Request $request, string $bucket): JsonResponse
    {
        $this->assertAdmin($request);

        $model = $this->store->bucket($bucket);

        if ($model->objects()->exists()) {
            throw StorageException::duplicate('The bucket you tried to delete is not empty');
        }

        $model->delete();

        return response()->json(['message' => 'Successfully deleted']);
    }

    private function assertAdmin(Request $request): void
    {
        if (! $this->store->authorizer()->canManageBuckets($request->user())) {
            throw StorageException::forbidden('Only storage administrators can manage buckets');
        }
    }
}
