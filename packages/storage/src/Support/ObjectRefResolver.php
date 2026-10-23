<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Support;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use SupabaseLaravel\Storage\Contracts\DatabaseContext;
use SupabaseLaravel\Storage\Models\StorageObject;

/**
 * Turns a client reference `{bucket, path}` into the storage object it names,
 * for the given user only: the row is read under the user's database role
 * (RLS mode: the policies hide what they may not see, whatever the route
 * that validates) and must be owned by them. Everything else (missing,
 * someone else's, only visible because the bucket is public, an
 * administrator looking at a member's file) answers null, so a reference
 * never attaches a file one does not own and never reveals whether a
 * foreign path exists.
 *
 * Same rule as Supabase Storage for ownership: `owner_id` compared with
 * `auth.uid()` (https://supabase.com/docs/guides/storage/security/access-control).
 */
class ObjectRefResolver
{
    public function __construct(private readonly DatabaseContext $context) {}

    public function owned(ObjectRef $ref, Authenticatable $user): ?StorageObject
    {
        $ownerId = (string) $user->getAuthIdentifier();

        /** @var Closure(): (StorageObject|null) $query */
        $query = static fn (): ?StorageObject => StorageObject::query()
            ->with('bucket')
            ->where('bucket_id', $ref->bucket)
            ->where('name', $ref->path)
            ->first();

        $object = $this->context->asUser($user, $query);

        if ($object === null || (string) $object->owner_id !== $ownerId) {
            return null;
        }

        return $object;
    }
}
