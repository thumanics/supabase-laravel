<?php

namespace SupabaseLaravel\Storage\Authorization;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use SupabaseLaravel\Storage\Contracts\AdminResolver;
use SupabaseLaravel\Storage\Contracts\StorageAuthorizer;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;

/**
 * Authorizer for the RLS mode: the request runs inside the `rls` middleware
 * transaction under the caller's Postgres role, so row access is decided by
 * the RLS policies of storage_buckets / storage_objects. This class only
 * refuses what RLS cannot express here: bucket administration and writes by
 * guests. Use it only once those table policies exist (see README).
 */
class RlsAuthorizer implements StorageAuthorizer
{
    public function __construct(private readonly AdminResolver $admins) {}

    public function canManageBuckets(?Authenticatable $user): bool
    {
        return $this->admins->isAdmin($user);
    }

    public function canViewBucket(?Authenticatable $user, Bucket $bucket): bool
    {
        return true;
    }

    public function canCreateObject(?Authenticatable $user, Bucket $bucket, string $name): bool
    {
        return $user !== null;
    }

    public function canReadObject(?Authenticatable $user, StorageObject $object): bool
    {
        return true;
    }

    public function canUpdateObject(?Authenticatable $user, StorageObject $object): bool
    {
        return $user !== null;
    }

    public function canDeleteObject(?Authenticatable $user, StorageObject $object): bool
    {
        return $user !== null;
    }

    public function scopeVisibleBuckets(Builder $query, ?Authenticatable $user): Builder
    {
        return $query;
    }

    public function scopeReadableObjects(Builder $query, ?Authenticatable $user, Bucket $bucket): Builder
    {
        return $query;
    }
}
