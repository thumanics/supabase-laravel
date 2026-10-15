<?php

namespace SupabaseLaravel\Storage\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use SupabaseLaravel\Storage\Contracts\AdminResolver;
use SupabaseLaravel\Storage\Models\Bucket;

/**
 * Buckets are administrated by storage admins; everybody may see a public
 * bucket, owners and admins see private ones.
 */
class BucketPolicy
{
    public function __construct(private readonly AdminResolver $admins) {}

    public function viewAny(?Authenticatable $user): bool
    {
        return $user !== null;
    }

    public function view(?Authenticatable $user, Bucket $bucket): bool
    {
        return $bucket->public
            || $this->admins->isAdmin($user)
            || ($user !== null && $bucket->owner_id !== null && $bucket->owner_id === (string) $user->getAuthIdentifier());
    }

    public function create(?Authenticatable $user): bool
    {
        return $this->admins->isAdmin($user);
    }

    public function update(?Authenticatable $user, Bucket $bucket): bool
    {
        return $this->admins->isAdmin($user);
    }

    public function delete(?Authenticatable $user, Bucket $bucket): bool
    {
        return $this->admins->isAdmin($user);
    }

    /**
     * @param  Builder<Bucket>  $query
     * @return Builder<Bucket>
     */
    public function scopeVisible(Builder $query, ?Authenticatable $user): Builder
    {
        if ($this->admins->isAdmin($user)) {
            return $query;
        }

        return $query->where(function (Builder $visible) use ($user): void {
            $visible->where('public', true);

            if ($user !== null) {
                $visible->orWhere('owner_id', (string) $user->getAuthIdentifier());
            }
        });
    }
}
