<?php

namespace SupabaseLaravel\Storage\Authorization;

use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use SupabaseLaravel\Storage\Contracts\StorageAuthorizer;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\Policies\BucketPolicy;
use SupabaseLaravel\Storage\Policies\StorageObjectPolicy;

/**
 * Default authorizer: every decision goes through the Laravel Gate, i.e. the
 * policies registered for Bucket and StorageObject (overridable with
 * Gate::policy() in the application). Query scoping is read from the
 * policies' `scope*` methods so one class holds the whole rule.
 */
class PolicyAuthorizer implements StorageAuthorizer
{
    public function __construct(private readonly Gate $gate) {}

    public function canManageBuckets(?Authenticatable $user): bool
    {
        return $this->gate->forUser($user)->allows('create', Bucket::class);
    }

    public function canViewBucket(?Authenticatable $user, Bucket $bucket): bool
    {
        return $this->gate->forUser($user)->allows('view', $bucket);
    }

    public function canCreateObject(?Authenticatable $user, Bucket $bucket, string $name): bool
    {
        return $this->gate->forUser($user)->allows('create', [StorageObject::class, $bucket, $name]);
    }

    public function canReadObject(?Authenticatable $user, StorageObject $object): bool
    {
        return $this->gate->forUser($user)->allows('view', $object);
    }

    public function canUpdateObject(?Authenticatable $user, StorageObject $object): bool
    {
        return $this->gate->forUser($user)->allows('update', $object);
    }

    public function canDeleteObject(?Authenticatable $user, StorageObject $object): bool
    {
        return $this->gate->forUser($user)->allows('delete', $object);
    }

    public function scopeVisibleBuckets(Builder $query, ?Authenticatable $user): Builder
    {
        $policy = $this->gate->getPolicyFor(Bucket::class);

        if ($policy instanceof BucketPolicy) {
            return $policy->scopeVisible($query, $user);
        }

        return $query->where('public', true);
    }

    public function scopeReadableObjects(Builder $query, ?Authenticatable $user, Bucket $bucket): Builder
    {
        $policy = $this->gate->getPolicyFor(StorageObject::class);

        if ($policy instanceof StorageObjectPolicy) {
            return $policy->scopeReadable($query, $user, $bucket);
        }

        return $bucket->public ? $query : $query->whereRaw('false');
    }
}
