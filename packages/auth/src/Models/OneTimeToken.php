<?php

namespace SupabaseLaravel\Auth\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property int $user_id
 * @property string $type
 * @property string $token_hash
 * @property ?string $relates_to
 * @property Carbon $expires_at
 * @property ?Carbon $used_at
 */
class OneTimeToken extends Model
{
    use HasUuids;

    public const MAGIC_LINK = 'magiclink';

    public const INVITE = 'invite';

    /** Confirms a new e-mail address: `relates_to` is that address. */
    public const EMAIL_CHANGE = 'email_change';

    protected $table = 'auth_one_time_tokens';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'used_at' => 'datetime',
        ];
    }

    public function isUsable(): bool
    {
        return $this->used_at === null && $this->expires_at->isFuture();
    }
}
