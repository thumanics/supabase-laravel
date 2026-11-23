<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A scoped personal access token (`sl_pat_…`, App\Services\Tokens). Only the
 * SHA-256 of the token is stored.
 *
 * @property string $id
 * @property int $user_id
 * @property string $name
 * @property string $prefix
 * @property string $token_hash
 * @property list<string> $scopes
 * @property list<string>|null $tables
 * @property list<string>|null $buckets
 * @property list<string>|null $ip_allowlist
 * @property Carbon $expires_at
 * @property Carbon|null $last_used_at
 * @property string|null $last_used_ip
 * @property Carbon|null $revoked_at
 * @property string|null $revoked_reason
 * @property string $kind personal|oauth
 * @property string|null $oauth_client_id
 */
class AccessToken extends Model
{
    use HasUuids;

    protected $table = 'access_tokens';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return [
            'scopes' => 'array',
            'tables' => 'array',
            'buckets' => 'array',
            'ip_allowlist' => 'array',
            'expires_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return BelongsTo<OAuthClient, $this>
     */
    public function oauthClient(): BelongsTo
    {
        return $this->belongsTo(OAuthClient::class, 'oauth_client_id');
    }

    public function isOauth(): bool
    {
        return $this->kind === 'oauth';
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isActive(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired();
    }

    public function can(string $scope): bool
    {
        return in_array($scope, $this->scopes, true);
    }
}
