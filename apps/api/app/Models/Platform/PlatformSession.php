<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A console session of a platform administrator (registry, connection
 * `platform`). Only the sha256 of its token is stored.
 *
 * @property int $id
 * @property int $platform_user_id
 * @property string $hash
 * @property string $state pending_totp, active
 * @property string|null $ip
 * @property string|null $user_agent
 * @property int $failed_attempts failed re-authentications of this session
 * @property Carbon|null $reauthenticated_at
 * @property Carbon|null $last_seen_at
 * @property Carbon $expires_at
 * @property-read PlatformUser|null $user
 */
class PlatformSession extends Model
{
    public const PENDING = 'pending_totp';

    public const ACTIVE = 'active';

    protected $connection = 'platform';

    protected $table = 'platform_sessions';

    protected $guarded = [];

    protected $hidden = ['hash'];

    protected function casts(): array
    {
        return [
            'reauthenticated_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<PlatformUser, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(PlatformUser::class, 'platform_user_id');
    }
}
