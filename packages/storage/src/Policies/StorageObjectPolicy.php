<?php

namespace SupabaseLaravel\Storage\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use SupabaseLaravel\Storage\Contracts\AdminResolver;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;

/**
 * Default object rules:
 *  - read: admin, owner, or anybody when the bucket is public;
 *  - create: any authenticated user (who becomes the owner);
 *  - update / delete (and overwrite through upsert): admin or owner.
 *
 * Override with Gate::policy(StorageObject::class, YourPolicy::class); keep a
 * `scopeReadable()` method so listings follow the same rule.
 */
class StorageObjectPolicy
{
    public function __construct(private readonly AdminResolver $admins) {}

    public function view(?Authenticatable $user, StorageObject $object): bool
    {
        return $object->bucket->public || $this->admins->isAdmin($user) || $this->owns($user, $object);
    }

    public function create(?Authenticatable $user, Bucket $bucket, string $name = ''): bool
    {
        return $user !== null;
    }

    public function update(?Authenticatable $user, StorageObject $object): bool
    {
        return $this->admins->isAdmin($user) || $this->owns($user, $object);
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

    private function owns(?Authenticatable $user, StorageObject $object): bool
    {
        return $user !== null
            && $object->owner_id !== null
            && $object->owner_id === (string) $user->getAuthIdentifier();
    }
}
