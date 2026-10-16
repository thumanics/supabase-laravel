<?php

namespace SupabaseLaravel\Storage\Policies;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use SupabaseLaravel\Storage\Contracts\AdminResolver;
use SupabaseLaravel\Storage\Models\Bucket;

/**
 * Buckets are administrated by storage admins; everybody may see a public
 * bucket, owners and admins see private ones, and every signed-in account
 * sees a bucket open to member uploads (`allow_member_uploads`).
 *
 * Writing objects into a bucket (`upload`): its owner, the admins, and every
 * signed-in account when the bucket is open to member uploads. A public
 * bucket only opens reads (Supabase:
 * https://supabase.com/docs/guides/storage/buckets/fundamentals).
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
            || $bucket->isOwnedBy($user)
            || ($user !== null && $bucket->allow_member_uploads);
    }

    /**
     * Whether the user may add, overwrite or move objects into the bucket.
     */
    public function upload(?Authenticatable $user, Bucket $bucket): bool
    {
        return $user !== null
            && ($this->admins->isAdmin($user) || $bucket->isOwnedBy($user) || $bucket->allow_member_uploads);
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
                $visible->orWhere('owner_id', (string) $user->getAuthIdentifier())
                    ->orWhere('allow_member_uploads', true);
            }
        });
    }
}
