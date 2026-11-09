<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Concerns;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use SupabaseLaravel\Storage\Contracts\DatabaseContext;
use SupabaseLaravel\Storage\Contracts\LinksStorageObjects;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\Models\StorageObjectLink;
use SupabaseLaravel\Storage\Relations\StringKeyedMorphMany;
use SupabaseLaravel\Storage\Support\ObjectLinker;
use SupabaseLaravel\Storage\Support\ObjectRef;

/**
 * Attaches storage objects to the fields of a model through the polymorphic
 * `storage_object_links` table (the model implements
 * Contracts\LinksStorageObjects).
 *
 * Why a link table rather than a jsonb column on the entity: one place to
 * find the objects nobody references any more (the pruning command scans a
 * single table instead of every entity), a foreign key that drops the link
 * with the object, a detach timestamp that says since when an object is an
 * orphan, and one set of row policies for every entity (migration
 * add_rls_policies_to_storage_object_links_table in apps/api). The entity
 * may still keep a plain column (e.g. `users.photo` = `bucket/path`) for
 * listings and /rest/v1 selects; the link is the source of truth.
 *
 * Deleting the model (a hard delete) detaches its objects; they are removed
 * later by `storage:prune-orphans`, never synchronously in the request.
 *
 * Links, objects and buckets are read as the service role
 * (Contracts\DatabaseContext): the entity shows its attached objects
 * whoever uploaded them (an administrator's object on a member's profile),
 * and the bucket is read like Supabase Storage reads it, as superuser. A
 * listing preloads them in three queries with preloadStorageObjects().
 *
 * @mixin Model
 */
trait HasStorageObjects // @phpstan-ignore trait.unused (used by the application's entities, analysed there)
{
    public static function bootHasStorageObjects(): void
    {
        static::deleted(static function (Model $model): void {
            if (method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting()) {
                return;
            }

            /** @var Model&LinksStorageObjects $model */
            $model->detachStorageObjects();
        });
    }

    /**
     * `linkable_id` is a varchar: a relation that binds the keys as strings
     * when it eager loads (see StringKeyedMorphMany), whatever the key type of
     * the model.
     *
     * @return MorphMany<StorageObjectLink, $this>
     */
    public function storageObjectLinks(): MorphMany
    {
        $instance = $this->newRelatedInstance(StorageObjectLink::class);
        $table = $instance->getTable();

        return new StringKeyedMorphMany($instance->newQuery(), $this, "{$table}.linkable_type", "{$table}.linkable_id", $this->getKeyName());
    }

    /**
     * @return Collection<int, StorageObject>
     */
    public function storageObjects(string $field): Collection
    {
        /** @var Collection<int, StorageObjectLink> $links */
        $links = $this->relationLoaded('storageObjectLinks')
            ? $this->getRelation('storageObjectLinks')
            : self::storageContext()->asService(fn (): Collection => $this->storageObjectLinks()->with('object.bucket')->get());

        if ($links->contains(static fn (StorageObjectLink $link): bool => ! $link->relationLoaded('object') || ($link->object !== null && ! $link->object->relationLoaded('bucket')))) {
            self::storageContext()->asService(static fn (): Collection => $links->loadMissing('object.bucket'));
        }

        /** @var Collection<int, StorageObject> $objects */
        $objects = $links
            ->filter(static fn (StorageObjectLink $link): bool => $link->isActive() && $link->field === $field && $link->object !== null)
            ->sortBy('position')
            ->map(static fn (StorageObjectLink $link): StorageObject => $link->object)
            ->values();

        return $objects;
    }

    public function storageObject(string $field): ?StorageObject
    {
        return $this->storageObjects($field)->first();
    }

    /**
     * Loads the links, objects and buckets of several models at once (three
     * queries, as the service role), so that a listing rendered by a resource
     * does not query them per row. Models whose links are loaded are skipped.
     *
     * @param  iterable<int, Model>  $models
     */
    public static function preloadStorageObjects(iterable $models): void
    {
        $models = Collection::make($models)->filter(
            static fn (Model $model): bool => $model instanceof LinksStorageObjects && ! $model->relationLoaded('storageObjectLinks'),
        );

        if ($models->isEmpty()) {
            return;
        }

        self::storageContext()->asService(static fn (): Collection => $models->loadMissing('storageObjectLinks.object.bucket'));
    }

    private static function storageContext(): DatabaseContext
    {
        return app(DatabaseContext::class);
    }

    /**
     * References `{bucket, path, name, size, type}` of the objects attached
     * to the field, the shape the Formly `file` field reads back.
     *
     * @return list<array{bucket: string, path: string, name: string|null, size: int|null, type: string|null}>
     */
    public function storageObjectRefs(string $field): array
    {
        return $this->storageObjects($field)
            ->map(static fn (StorageObject $object): array => $object->toRef()->toArray())
            ->all();
    }

    /**
     * @param  list<ObjectRef|array<string, mixed>>  $refs
     * @return Collection<int, StorageObject>
     */
    public function syncStorageObjects(string $field, array $refs, Authenticatable $owner): Collection
    {
        /** @var Model&LinksStorageObjects $this */
        return app(ObjectLinker::class)->sync($this, $field, $refs, $owner);
    }

    public function detachStorageObjects(?string $field = null): int
    {
        /** @var Model&LinksStorageObjects $this */
        return app(ObjectLinker::class)->detach($this, $field);
    }
}
