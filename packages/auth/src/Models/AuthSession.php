<?php

namespace SupabaseLaravel\Auth\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use SupabaseLaravel\Auth\Database\Factories\AuthSessionFactory;

/**
 * One login on one device: a browser session (Laravel session cookie) or a
 * token client (ES256 access token + refresh token). Carries the assurance
 * level: aal1 after the password, aal2 after a second factor.
 *
 * @property string $id
 * @property int $user_id
 * @property string $kind
 * @property string $aal
 * @property ?string $aal_factor
 * @property ?string $ip
 * @property ?string $user_agent
 * @property ?string $device_name
 * @property ?string $session_hash
 * @property ?int $idle_timeout_minutes
 * @property ?Carbon $last_seen_at
 * @property ?Carbon $verified_at
 * @property ?Carbon $reauthenticated_at
 * @property ?Carbon $expires_at
 * @property ?Carbon $revoked_at
 * @property ?string $revoked_reason
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class AuthSession extends Model
{
    /** @use HasFactory<AuthSessionFactory> */
    use HasFactory, HasUuids;

    public const KIND_BROWSER = 'browser';

    public const KIND_TOKEN = 'token';

    public const AAL1 = 'aal1';

    public const AAL2 = 'aal2';

    protected $table = 'auth_sessions';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
            'verified_at' => 'datetime',
            'reauthenticated_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    protected static function newFactory(): AuthSessionFactory
    {
        return AuthSessionFactory::new();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(config('auth.providers.users.model'), 'user_id');
    }

    public function refreshTokens(): HasMany
    {
        return $this->hasMany(RefreshToken::class, 'session_id');
    }

    /** @param  Builder<AuthSession>  $query */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')
            ->where(fn (Builder $q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isExpired(?Carbon $at = null): bool
    {
        $at ??= now();

        if ($this->expires_at !== null && $this->expires_at->lte($at)) {
            return true;
        }

        if ($this->idle_timeout_minutes !== null && $this->idle_timeout_minutes > 0) {
            $reference = $this->last_seen_at ?? $this->created_at;

            if ($reference !== null && $reference->copy()->addMinutes($this->idle_timeout_minutes)->lte($at)) {
                return true;
            }
        }

        return false;
    }

    public function isUsable(): bool
    {
        return ! $this->isRevoked() && ! $this->isExpired();
    }

    public function isAal2(): bool
    {
        return $this->aal === self::AAL2;
    }

    /**
     * Moment of the last credential check usable for reauthentication:
     * the login (password), the second factor or an explicit reauthentication.
     */
    public function lastAuthenticatedAt(): Carbon
    {
        $moments = array_filter([$this->created_at, $this->verified_at, $this->reauthenticated_at]);

        return collect($moments)->max() ?? $this->created_at;
    }

    /**
     * @return array<string, mixed>
     */
    public function toDevice(?string $currentId = null): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'aal' => $this->aal,
            'ip' => $this->ip,
            'user_agent' => $this->user_agent,
            'device_name' => $this->device_name,
            'created_at' => $this->created_at?->toIso8601String(),
            'last_seen_at' => $this->last_seen_at?->toIso8601String(),
            'expires_at' => $this->expires_at?->toIso8601String(),
            'current' => $currentId !== null && $currentId === $this->id,
        ];
    }
}
