<?php

namespace SupabaseLaravel\Storage\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * State of a TUS upload. Received bytes are stored as numbered parts on the
 * private disk under `partsDirectory()` until `upload_offset` reaches
 * `upload_length`.
 *
 * @property string $id
 * @property string $bucket_id
 * @property string $object_name
 * @property string $owner_id
 * @property int $upload_length
 * @property int $upload_offset
 * @property int $parts
 * @property bool $upsert
 * @property array<string, mixed>|null $metadata
 * @property Carbon $expires_at
 * @property-read Bucket $bucket
 */
class ResumableUpload extends Model
{
    use HasUuids;

    protected $table = 'storage_resumable_uploads';

    /**
     * @var list<string>
     */
    protected $fillable = [
        'bucket_id',
        'object_name',
        'owner_id',
        'upload_length',
        'upload_offset',
        'parts',
        'upsert',
        'metadata',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'upload_length' => 'integer',
            'upload_offset' => 'integer',
            'parts' => 'integer',
            'upsert' => 'boolean',
            'metadata' => 'array',
            'expires_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Bucket, $this>
     */
    public function bucket(): BelongsTo
    {
        return $this->belongsTo(Bucket::class, 'bucket_id');
    }

    public function partsDirectory(): string
    {
        return 'resumable/'.$this->id;
    }

    public function partKey(int $index): string
    {
        return $this->partsDirectory().'/part_'.str_pad((string) $index, 6, '0', STR_PAD_LEFT);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
