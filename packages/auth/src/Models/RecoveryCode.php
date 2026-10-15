<?php

namespace SupabaseLaravel\Auth\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $code_hash
 * @property ?Carbon $used_at
 */
class RecoveryCode extends Model
{
    protected $table = 'auth_recovery_codes';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'used_at' => 'datetime',
        ];
    }
}
