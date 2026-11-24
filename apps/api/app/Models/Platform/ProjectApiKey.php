<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An API key of a project (registry of the projects, connection `platform`).
 * Only the sha256 of the key is stored.
 *
 * @property int $id
 * @property int $project_id
 * @property string $kind
 * @property string $name
 * @property string $prefix
 * @property string $hash
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 */
class ProjectApiKey extends Model
{
    public const PUBLISHABLE = 'publishable';

    public const SECRET = 'secret';

    protected $connection = 'platform';

    protected $table = 'project_api_keys';

    protected $guarded = [];

    protected $hidden = ['hash'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
