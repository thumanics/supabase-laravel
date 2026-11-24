<?php

declare(strict_types=1);

namespace App\Models\Platform;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An administrator of the platform (registry, connection `platform`). Never a
 * user of a project: it has no guard of the application, only the console
 * sessions of App\Platform\Console\PlatformAuth.
 *
 * @property int $id
 * @property string $email
 * @property string $name
 * @property string $password
 * @property string|null $totp_secret
 * @property Carbon|null $totp_confirmed_at
 * @property int|null $totp_last_counter
 * @property int $failed_attempts
 * @property Carbon|null $locked_until
 * @property Carbon|null $last_login_at
 * @property Carbon|null $disabled_at
 */
class PlatformUser extends Model
{
    protected $connection = 'platform';

    protected $table = 'platform_users';

    protected $guarded = [];

    protected $hidden = ['password', 'totp_secret'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'totp_secret' => 'encrypted',
            'totp_confirmed_at' => 'datetime',
            'locked_until' => 'datetime',
            'last_login_at' => 'datetime',
            'disabled_at' => 'datetime',
        ];
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    public function hasTotp(): bool
    {
        return $this->totp_secret !== null && $this->totp_confirmed_at !== null;
    }
}
