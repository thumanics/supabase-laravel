<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Storage\Contracts\LinksStorageObjects;
use SupabaseLaravel\Storage\Exceptions\StorageException;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\Models\StorageObjectLink;

/**
 * Attaches storage objects to a field of an entity (table
 * `storage_object_links`), one transaction per call:
 *
 * - every reference is resolved for the acting user (owned by them, read
 *   under their role: ObjectRefResolver), an unknown or foreign one aborts
 *   the whole call (422-like StorageException, never a partial link);
 * - links of the field that are not in the new list are detached
 *   (`detached_at = now()`): the object becomes an orphan the pruning
 *   command removes after `supabase-storage.links.orphan_ttl_hours`;
 * - objects already linked keep their row (position refreshed), new ones get
 *   a row.
 */
class ObjectLinker
{
    public function __construct(private readonly ObjectRefResolver $resolver) {}

    /**
     * @param  list<ObjectRef|array<string, mixed>>  $refs
     * @return Collection<int, StorageObject> the objects now linked, in the order given
     *
     * @throws StorageException when a reference is malformed, unknown or not owned by the user
     */
    public function sync(Model&LinksStorageObjects $model, string $field, array $refs, Authenticatable $owner): Collection
    {
        $objects = [];

        foreach ($refs as $index => $value) {
            $ref = ObjectRef::tryFrom($value);
            $object = $ref === null ? null : $this->resolver->owned($ref, $owner);

            if ($object === null) {
                throw new StorageException(422, 'invalid_object_reference', "Reference #{$index} of [{$field}] is malformed, unknown or not owned by the user.");
            }

            $objects[$object->id] = $object;
        }

        $ids = array_keys($objects);

        DB::connection($model->getConnectionName())->transaction(function () use ($model, $field, $ids): void {
            $active = $model->storageObjectLinks()->active()->where('field', $field)->get()->keyBy('object_id');

            foreach ($active as $objectId => $link) {
                if (! in_array((string) $objectId, $ids, true)) {
                    $link->forceFill(['detached_at' => now()])->save();
                }
            }

            foreach ($ids as $position => $objectId) {
                $link = $active->get($objectId);

                if ($link instanceof StorageObjectLink) {
                    if ($link->position !== $position) {
                        $link->forceFill(['position' => $position])->save();
                    }

                    continue;
                }

                $model->storageObjectLinks()->create([
                    'object_id' => $objectId,
                    'field' => $field,
                    'position' => $position,
                ]);
            }
        });

        $model->unsetRelation('storageObjectLinks');

        return new Collection(array_values($objects));
    }

    /**
     * Detach every active link of the entity (one field, or all of them).
     *
     * @return int number of links detached
     */
    public function detach(Model&LinksStorageObjects $model, ?string $field = null): int
    {
        $query = $model->storageObjectLinks()->active();

        if ($field !== null) {
            $query->where('field', $field);
        }

        $count = $query->update(['detached_at' => now()]);
        $model->unsetRelation('storageObjectLinks');

        return $count;
    }
}
