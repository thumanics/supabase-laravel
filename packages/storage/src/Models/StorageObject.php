<?php

namespace SupabaseLaravel\Storage\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Metadata row of a stored file. The bytes live on the Flysystem disk under
 * `diskKey()`, derived from `version` only (never from client input), so a
 * rename/move is a pure database update and an overwrite writes a new version
 * before the old one is removed.
 *
 * @property string $id
 * @property string $bucket_id
 * @property string $name
 * @property string|null $owner_id
 * @property array<string, mixed>|null $metadata
 * @property array<string, mixed>|null $user_metadata
 * @property string $version
 * @property Carbon|null $last_accessed_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Bucket $bucket
 */
class StorageObject extends Model
{
    use HasUuids;

    protected $table = 'storage_objects';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'bucket_id',
        'name',
        'owner_id',
        'metadata',
        'user_metadata',
        'version',
        'last_accessed_at',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
            'user_metadata' => 'array',
            'last_accessed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Bucket, $this>
     */
    public function bucket(): BelongsTo
    {
        return $this->belongsTo(Bucket::class, 'bucket_id');
    }

    public static function diskKeyFor(string $version): string
    {
        return 'objects/'.substr($version, 0, 2).'/'.$version;
    }

    public function diskKey(): string
    {
        return self::diskKeyFor($this->version);
    }

    public function mimeType(): string
    {
        return (string) ($this->metadata['mimetype'] ?? 'application/octet-stream');
    }

    public function size(): int
    {
        return (int) ($this->metadata['size'] ?? 0);
    }

    public function eTag(): string
    {
        return (string) ($this->metadata['eTag'] ?? '');
    }

    public function cacheControl(): string
    {
        return (string) ($this->metadata['cacheControl'] ?? 'max-age='.(int) config('supabase-storage.default_cache_control'));
    }

    /**
     * Supabase JSON shape (list / info endpoints).
     *
     * @return array<string, mixed>
     */
    public function toApi(bool $withBucket = false): array
    {
        $data = [
            'id' => $this->id,
            'name' => $this->name,
            'owner' => $this->owner_id,
            'owner_id' => $this->owner_id,
            'version' => $this->version,
            'metadata' => $this->metadata,
            'user_metadata' => $this->user_metadata,
            'created_at' => $this->created_at?->toIso8601ZuluString(),
            'updated_at' => $this->updated_at?->toIso8601ZuluString(),
            'last_accessed_at' => $this->last_accessed_at?->toIso8601ZuluString(),
        ];

        if ($withBucket) {
            $data['bucket_id'] = $this->bucket_id;
        }

        return $data;
    }
}
