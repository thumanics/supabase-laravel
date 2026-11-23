<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An access key of the S3 compatible storage endpoint (Studio > Stockage >
 * Accès S3). Its secret is in the vault, never here.
 *
 * @property int $id
 * @property string $access_key_id
 * @property string $name
 * @property list<string> $buckets
 * @property bool $read_only
 * @property ?Carbon $expires_at
 * @property ?Carbon $revoked_at
 * @property ?Carbon $last_used_at
 * @property ?int $created_by
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class StorageS3Key extends Model
{
    protected $table = 'storage_s3_keys';

    protected $fillable = ['access_key_id', 'name', 'buckets', 'read_only', 'expires_at', 'revoked_at', 'last_used_at', 'created_by'];

    protected function casts(): array
    {
        return [
            'buckets' => 'array',
            'read_only' => 'boolean',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_used_at' => 'datetime',
            'created_by' => 'integer',
        ];
    }

    public function isUsable(): bool
    {
        return $this->revoked_at === null && ($this->expires_at === null || $this->expires_at->isFuture());
    }

    public function status(): string
    {
        return match (true) {
            $this->revoked_at !== null => 'revoked',
            $this->expires_at !== null && ! $this->expires_at->isFuture() => 'expired',
            default => 'active',
        };
    }
}
