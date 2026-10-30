<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Storage\Contracts\DatabaseContext;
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
 *
 * The links are read and written as the service role (DatabaseContext):
 * under the caller's RLS context (/rest/v1) a link whose object belongs to
 * somebody else (a photo an administrator set with their own object) is
 * invisible to the entity's owner, so replacing it would leave the former
 * link active (two links, the wrong object returned, never pruned). The
 * ownership of the NEW references is already checked under the user's role
 * by ObjectRefResolver; which links the entity keeps is the entity's
 * decision, not a row the caller must be allowed to see.
 */
class ObjectLinker
{
    public function __construct(
        private readonly ObjectRefResolver $resolver,
        private readonly DatabaseContext $context,
    ) {}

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

        $this->context->asService(fn () => DB::connection($model->getConnectionName())->transaction(function () use ($model, $field, $ids): void {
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
        }));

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
        $count = $this->context->asService(function () use ($model, $field): int {
            $query = $model->storageObjectLinks()->active();

            if ($field !== null) {
                $query->where('field', $field);
            }

            return $query->update(['detached_at' => now()]);
        });
        $model->unsetRelation('storageObjectLinks');

        return $count;
    }
}
