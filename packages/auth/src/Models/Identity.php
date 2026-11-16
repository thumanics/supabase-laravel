<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An account as a single sign-on provider knows it: the pair (provider,
 * subject) is what opens the account after the first sign-in.
 *
 * @property string $id
 * @property int|string $user_id
 * @property string $provider_id
 * @property string $subject
 * @property ?Carbon $last_sign_in_at
 */
class Identity extends Model
{
    use HasUuids;

    protected $table = 'auth_identities';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['last_sign_in_at' => 'datetime'];
    }
}
