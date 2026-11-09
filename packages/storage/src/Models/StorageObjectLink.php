<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Link between an entity field (Concerns\HasStorageObjects) and a storage
 * object. A link is active while `detached_at` is null; a replaced or
 * removed object keeps a detached link, so the pruning command knows since
 * when the object is an orphan.
 *
 * @property int $id
 * @property string $object_id
 * @property string $linkable_type
 * @property string $linkable_id
 * @property string $field
 * @property int $position
 * @property Carbon|null $created_at
 * @property Carbon|null $detached_at
 * @property-read StorageObject $object
 * @property-read Model $linkable
 */
class StorageObjectLink extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'storage_object_links';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'object_id',
        'linkable_type',
        'linkable_id',
        'field',
        'position',
        'detached_at',
    ];

    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'detached_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<StorageObject, $this>
     */
    public function object(): BelongsTo
    {
        return $this->belongsTo(StorageObject::class, 'object_id');
    }

    /**
     * @return MorphTo<Model, $this>
     */
    public function linkable(): MorphTo
    {
        return $this->morphTo('linkable');
    }

    /**
     * @param  Builder<StorageObjectLink>  $query
     * @return Builder<StorageObjectLink>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('detached_at');
    }

    public function isActive(): bool
    {
        return $this->detached_at === null;
    }
}
