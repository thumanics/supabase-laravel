<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Relations;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * A morphMany whose foreign key column is a string (`storage_object_links.
 * linkable_id`, varchar so that uuid-keyed models can link objects too).
 *
 * Eloquent inlines the parent keys of an integer-keyed model when it eager
 * loads (`linkable_id in (1, 2)`, whereIntegerInRaw), and PostgreSQL refuses
 * to compare a varchar column with integers. Every path that eager loads the
 * relation hits it: `with()`, `load()`, and the restoration of a queued
 * notification or job that serialised the model with its links loaded. The
 * keys are bound as strings here instead.
 *
 * @template TRelatedModel of Model
 * @template TDeclaringModel of Model
 *
 * @extends MorphMany<TRelatedModel, TDeclaringModel>
 */
final class StringKeyedMorphMany extends MorphMany
{
    /**
     * @param  array<int, TDeclaringModel>  $models
     */
    public function addEagerConstraints(array $models): void
    {
        $keys = array_map(
            static fn (mixed $key): string => (string) $key,
            $this->getKeys($models, $this->localKey),
        );

        $this->getRelationQuery()->whereIn($this->foreignKey, $keys);
        $this->query->where($this->morphType, $this->morphClass);
    }
}
