<?php

namespace SupabaseLaravel\Auth\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $factor_id
 * @property ?string $ip
 * @property ?string $otp_id
 * @property int $attempts
 * @property ?Carbon $verified_at
 * @property Carbon $expires_at
 */
class MfaChallenge extends Model
{
    use HasUuids;

    public const MAX_ATTEMPTS = 3;

    protected $table = 'auth_mfa_challenges';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'verified_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function factor(): BelongsTo
    {
        return $this->belongsTo(MfaFactor::class, 'factor_id');
    }

    public function isOpen(): bool
    {
        return $this->verified_at === null
            && $this->expires_at->isFuture()
            && $this->attempts < self::MAX_ATTEMPTS;
    }
}
