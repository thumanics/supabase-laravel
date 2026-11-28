<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An API key of the platform management API (registry of the projects,
 * connection `platform`). Only the sha256 of the key is stored.
 *
 * @property int $id
 * @property string $name
 * @property string $prefix
 * @property string $hash
 * @property Carbon|null $last_used_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $revoked_at
 * @property list<string>|null $scopes
 * @property list<string>|null $project_refs
 */
class PlatformApiKey extends Model
{
    protected $connection = 'platform';

    protected $table = 'platform_api_keys';

    protected $guarded = [];

    protected $hidden = ['hash'];

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'scopes' => 'array',
            'project_refs' => 'array',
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

    /**
     * Whether the key holds a scope: `*` holds everything, `x:write` also
     * holds `x:read`. A key without scopes holds nothing.
     */
    public function can(string $scope): bool
    {
        $scopes = $this->scopes ?? [];

        if (in_array('*', $scopes, true) || in_array($scope, $scopes, true)) {
            return true;
        }

        return str_ends_with($scope, ':read')
            && in_array(substr($scope, 0, -5).':write', $scopes, true);
    }

    /** Whether the key may act on a project (no restriction: every project). */
    public function allowsProject(string $ref): bool
    {
        $refs = $this->project_refs ?? [];

        return $refs === [] || in_array($ref, $refs, true);
    }

    public function isRestrictedToProjects(): bool
    {
        return ($this->project_refs ?? []) !== [];
    }
}
