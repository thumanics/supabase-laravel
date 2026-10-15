<?php

namespace SupabaseLaravel\Storage\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;

/**
 * Single entry point the controllers use for every access decision.
 *
 * The default implementation (PolicyAuthorizer) asks the Laravel policies.
 * To move to Postgres RLS, bind an implementation that trusts the database
 * (see RlsAuthorizer) and enable `supabase-storage.rls`: the `rls`
 * middleware then runs the queries under the caller's role and the storage_*
 * table policies filter the rows.
 */
interface StorageAuthorizer
{
    public function canManageBuckets(?Authenticatable $user): bool;

    public function canViewBucket(?Authenticatable $user, Bucket $bucket): bool;

    public function canCreateObject(?Authenticatable $user, Bucket $bucket, string $name): bool;

    public function canReadObject(?Authenticatable $user, StorageObject $object): bool;

    public function canUpdateObject(?Authenticatable $user, StorageObject $object): bool;

    public function canDeleteObject(?Authenticatable $user, StorageObject $object): bool;

    /**
     * Restrict a bucket query to the buckets the user may see.
     *
     * @param  Builder<Bucket>  $query
     * @return Builder<Bucket>
     */
    public function scopeVisibleBuckets(Builder $query, ?Authenticatable $user): Builder;

    /**
     * Restrict an object query (already limited to $bucket) to readable rows.
     *
     * @param  Builder<StorageObject>  $query
     * @return Builder<StorageObject>
     */
    public function scopeReadableObjects(Builder $query, ?Authenticatable $user, Bucket $bucket): Builder;
}
