<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One project of the registry (connection `platform`). The password of its
 * database is encrypted with the application key.
 *
 * @property int $id
 * @property string $ref
 * @property string $name
 * @property string $status
 * @property string $db_host
 * @property string $db_port
 * @property string $db_name
 * @property string $db_username
 * @property string|null $db_password
 * @property string|null $db_read_host
 * @property string|null $storage_root
 * @property string|null $cache_prefix
 * @property string|null $jwt_issuer
 * @property string|null $realtime_tenant
 * @property Carbon|null $suspended_at
 * @property string|null $suspension_reason
 * @property string|null $last_migration
 * @property Carbon|null $purge_after
 * @property array<string, mixed>|null $limits
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class PlatformProject extends Model
{
    protected $connection = 'platform';

    protected $table = 'projects';

    protected $guarded = [];

    protected $hidden = ['db_password'];

    protected function casts(): array
    {
        return [
            'db_password' => 'encrypted',
            'suspended_at' => 'datetime',
            'purge_after' => 'datetime',
            'limits' => 'array',
        ];
    }

    /** @return HasMany<ProjectDomain, $this> */
    public function domains(): HasMany
    {
        return $this->hasMany(ProjectDomain::class, 'project_id');
    }

    /** @return HasMany<ProjectOrigin, $this> */
    public function origins(): HasMany
    {
        return $this->hasMany(ProjectOrigin::class, 'project_id');
    }

    /** @return HasMany<ProjectSecret, $this> */
    public function secrets(): HasMany
    {
        return $this->hasMany(ProjectSecret::class, 'project_id');
    }

    /** @return HasMany<ProjectOperation, $this> */
    public function operations(): HasMany
    {
        return $this->hasMany(ProjectOperation::class, 'project_id');
    }
}
