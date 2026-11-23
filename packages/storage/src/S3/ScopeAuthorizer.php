<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\S3;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use SupabaseLaravel\Storage\Contracts\StorageAuthorizer;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;

/**
 * The authorizer the object store works with for one S3 access key.
 *
 * An S3 key is no user: it acts as the service (it does not go through
 * the row policies of the objects) but ONLY inside the buckets it was
 * given, and only to read when it is read-only. Everything outside of
 * that perimeter is refused here, whatever the database would allow.
 */
final class ScopeAuthorizer implements StorageAuthorizer
{
    public function __construct(private readonly S3Credential $credential) {}

    public function canManageBuckets(?Authenticatable $user): bool
    {
        return false;
    }

    public function canViewBucket(?Authenticatable $user, Bucket $bucket): bool
    {
        return $this->credential->reaches($bucket->id);
    }

    public function canCreateObject(?Authenticatable $user, Bucket $bucket, string $name): bool
    {
        return $this->writes($bucket->id);
    }

    public function canReadObject(?Authenticatable $user, StorageObject $object): bool
    {
        return $this->credential->reaches($object->bucket_id);
    }

    public function canUpdateObject(?Authenticatable $user, StorageObject $object): bool
    {
        return $this->writes($object->bucket_id);
    }

    public function canDeleteObject(?Authenticatable $user, StorageObject $object): bool
    {
        return $this->writes($object->bucket_id);
    }

    public function scopeVisibleBuckets(Builder $query, ?Authenticatable $user): Builder
    {
        return $query->whereIn('id', $this->credential->buckets === [] ? [''] : $this->credential->buckets);
    }

    public function scopeReadableObjects(Builder $query, ?Authenticatable $user, Bucket $bucket): Builder
    {
        return $this->credential->reaches($bucket->id) ? $query : $query->whereRaw('1 = 0');
    }

    private function writes(string $bucketId): bool
    {
        return ! $this->credential->readOnly && $this->credential->reaches($bucketId);
    }
}
