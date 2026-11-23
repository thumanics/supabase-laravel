<?php

declare(strict_types=1);

namespace SupabaseLaravel\Storage\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A multipart upload of the S3 endpoint in progress. Bound to the access
 * key that created it, its bucket and its object name: an upload id alone
 * opens nothing.
 *
 * @property string $id
 * @property string $bucket_id
 * @property string $name
 * @property string $access_key_id
 * @property string|null $content_type
 * @property string|null $cache_control
 * @property array<string, mixed>|null $user_metadata
 * @property array<int|string, array{etag: string, size: int, at: string}>|null $parts
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class S3MultipartUpload extends Model
{
    use HasUuids;

    protected $table = 'storage_s3_multipart_uploads';

    /**
     * @var list<string>
     */
    protected $fillable = ['bucket_id', 'name', 'access_key_id', 'content_type', 'cache_control', 'user_metadata', 'parts'];

    protected function casts(): array
    {
        return [
            'user_metadata' => 'array',
            'parts' => 'array',
        ];
    }

    public function partsDirectory(): string
    {
        return 's3-multipart/'.$this->id;
    }

    public function partKey(int $number): string
    {
        return $this->partsDirectory().'/'.sprintf('%05d', $number);
    }

    /**
     * @return array<int, array{etag: string, size: int, at: string}>
     */
    public function partList(): array
    {
        $parts = [];

        foreach ((array) $this->parts as $number => $part) {
            $parts[(int) $number] = $part;
        }

        ksort($parts);

        return $parts;
    }
}
