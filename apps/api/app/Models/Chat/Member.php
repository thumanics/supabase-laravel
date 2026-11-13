<?php

declare(strict_types=1);

namespace App\Models\Chat;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Membership of an account in a channel, with its role.
 *
 * @property int $id
 * @property string $channel_id
 * @property int $user_id
 * @property string $role
 */
class Member extends Model
{
    public const ROLE_OWNER = 'owner';

    public const ROLE_MODERATOR = 'moderator';

    public const ROLE_MEMBER = 'member';

    public const ROLES = [self::ROLE_OWNER, self::ROLE_MODERATOR, self::ROLE_MEMBER];

    protected $table = 'chat_members';

    protected $fillable = ['channel_id', 'user_id', 'role'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['user_id' => 'integer'];
    }

    /**
     * @return BelongsTo<Channel, $this>
     */
    public function channel(): BelongsTo
    {
        return $this->belongsTo(Channel::class, 'channel_id');
    }

    public function isStaff(): bool
    {
        return in_array($this->role, [self::ROLE_OWNER, self::ROLE_MODERATOR], true);
    }

    public function isOwner(): bool
    {
        return $this->role === self::ROLE_OWNER;
    }
}
