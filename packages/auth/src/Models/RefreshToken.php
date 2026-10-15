<?php

namespace SupabaseLaravel\Auth\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $session_id
 * @property int $user_id
 * @property string $token_hash
 * @property ?string $parent_id
 * @property ?string $successor
 * @property bool $revoked
 * @property ?Carbon $used_at
 * @property Carbon $expires_at
 */
class RefreshToken extends Model
{
    use HasUuids;

    protected $table = 'auth_refresh_tokens';

    protected $guarded = [];

    protected $hidden = ['token_hash', 'successor'];

    protected function casts(): array
    {
        return [
            'revoked' => 'boolean',
            'successor' => 'encrypted',
            'used_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(AuthSession::class, 'session_id');
    }

    public static function hashOf(string $plain): string
    {
        return hash('sha256', $plain);
    }
}
