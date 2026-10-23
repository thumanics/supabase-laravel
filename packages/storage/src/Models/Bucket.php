<?php

namespace SupabaseLaravel\Storage\Models;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $name
 * @property string|null $owner_id
 * @property bool $public
 * @property bool $allow_member_uploads
 * @property int|null $file_size_limit
 * @property list<string>|null $allowed_mime_types
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Bucket extends Model
{
    protected $table = 'storage_buckets';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * Only trusted code (BucketController after the admin policy) fills buckets.
     *
     * @var list<string>
     */
    protected $fillable = [
        'id',
        'name',
        'owner_id',
        'public',
        'allow_member_uploads',
        'file_size_limit',
        'allowed_mime_types',
    ];

    protected function casts(): array
    {
        return [
            'public' => 'boolean',
            'allow_member_uploads' => 'boolean',
            'file_size_limit' => 'integer',
            'allowed_mime_types' => 'array',
        ];
    }

    /**
     * @return HasMany<StorageObject, $this>
     */
    public function objects(): HasMany
    {
        return $this->hasMany(StorageObject::class, 'bucket_id');
    }

    public function isOwnedBy(?Authenticatable $user): bool
    {
        return $user !== null
            && $this->owner_id !== null
            && $this->owner_id === (string) $user->getAuthIdentifier();
    }

    /**
     * Effective size limit: the bucket limit, capped by the global ceiling.
     */
    public function effectiveSizeLimit(): int
    {
        $global = (int) config('supabase-storage.max_file_size');

        if ($this->file_size_limit === null || $this->file_size_limit <= 0) {
            return $global;
        }

        return min($global, $this->file_size_limit);
    }

    /**
     * True when the sniffed MIME type is accepted by the bucket (exact match
     * or `type/*` wildcard). A bucket without restriction accepts everything.
     */
    public function acceptsMimeType(string $mimeType): bool
    {
        $allowed = $this->allowed_mime_types;

        if ($allowed === null || $allowed === []) {
            return true;
        }

        $mimeType = strtolower($mimeType);

        foreach ($allowed as $pattern) {
            $pattern = strtolower(trim((string) $pattern));

            if ($pattern === $mimeType || $pattern === '*/*') {
                return true;
            }

            if (str_ends_with($pattern, '/*') && str_starts_with($mimeType, substr($pattern, 0, -1))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Supabase JSON shape of a bucket.
     *
     * @return array<string, mixed>
     */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'owner' => $this->owner_id,
            'owner_id' => $this->owner_id,
            'public' => $this->public,
            'allow_member_uploads' => (bool) $this->allow_member_uploads,
            'file_size_limit' => $this->file_size_limit,
            'allowed_mime_types' => $this->allowed_mime_types,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
        ];
    }
}
