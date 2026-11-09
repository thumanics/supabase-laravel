<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Contracts;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\Models\StorageObjectLink;
use SupabaseLaravel\Storage\Support\ObjectRef;

/**
 * An Eloquent model whose fields hold storage objects through the
 * `storage_object_links` table. Implemented by Concerns\HasStorageObjects.
 */
interface LinksStorageObjects
{
    /**
     * @return MorphMany<StorageObjectLink, Model>
     */
    public function storageObjectLinks(): MorphMany;

    /**
     * Objects currently attached to the field, in position order.
     *
     * @return Collection<int, StorageObject>
     */
    public function storageObjects(string $field): Collection;

    /**
     * First object attached to the field (single-file fields).
     */
    public function storageObject(string $field): ?StorageObject;

    /**
     * Replace the objects of the field by the referenced ones, as the given
     * user (who must own every referenced object); the objects no longer
     * referenced are detached and become orphans.
     *
     * @param  list<ObjectRef|array<string, mixed>>  $refs
     * @return Collection<int, StorageObject>
     */
    public function syncStorageObjects(string $field, array $refs, Authenticatable $owner): Collection;

    /**
     * Detach every object of the field (every field when null).
     */
    public function detachStorageObjects(?string $field = null): int;
}
