<?php

namespace SupabaseLaravel\Storage\Policies;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use SupabaseLaravel\Storage\Contracts\AdminResolver;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;

/**
 * Default object rules:
 *  - read: admin, owner, or anybody when the bucket is public;
 *  - create: a signed-in user (who becomes the owner) in a bucket that takes
 *    their uploads (BucketPolicy::upload: bucket owner, admin, or bucket
 *    open to member uploads);
 *  - update (overwrite through upsert, move): admin or owner, in a bucket
 *    that takes their uploads;
 *  - delete: admin or owner.
 *
 * Override with Gate::policy(StorageObject::class, YourPolicy::class); keep a
 * `scopeReadable()` method so listings follow the same rule.
 */
class StorageObjectPolicy
{
    public function __construct(
        private readonly AdminResolver $admins,
        private readonly Gate $gate,
    ) {}

    public function view(?Authenticatable $user, StorageObject $object): bool
    {
        return $object->bucket->public || $this->admins->isAdmin($user) || $this->owns($user, $object);
    }

    public function create(?Authenticatable $user, Bucket $bucket, string $name = ''): bool
    {
        return $user !== null && $this->canWriteInto($user, $bucket);
    }

    public function update(?Authenticatable $user, StorageObject $object): bool
    {
        return ($this->admins->isAdmin($user) || $this->owns($user, $object))
            && $this->canWriteInto($user, $object->bucket);
    }

    public function delete(?Authenticatable $user, StorageObject $object): bool
    {
        return $this->admins->isAdmin($user) || $this->owns($user, $object);
    }

    /**
     * @param  Builder<StorageObject>  $query
     * @return Builder<StorageObject>
     */
    public function scopeReadable(Builder $query, ?Authenticatable $user, Bucket $bucket): Builder
    {
        if ($bucket->public || $this->admins->isAdmin($user)) {
            return $query;
        }

        if ($user === null) {
            return $query->whereRaw('false');
        }

        return $query->where('owner_id', (string) $user->getAuthIdentifier());
    }

    /**
     * The bucket side of a write: BucketPolicy::upload, or the bucket policy
     * the application registered instead.
     */
    protected function canWriteInto(?Authenticatable $user, Bucket $bucket): bool
    {
        return $this->gate->forUser($user)->allows('upload', $bucket);
    }

    private function owns(?Authenticatable $user, StorageObject $object): bool
    {
        return $user !== null
            && $object->owner_id !== null
            && $object->owner_id === (string) $user->getAuthIdentifier();
    }
}
