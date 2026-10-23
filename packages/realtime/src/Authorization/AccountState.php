<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Authorization;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;

/**
 * Account checks shared by the default authorizers: a realtime subscription
 * outlives the request that authorised it, so a blocked or unverified
 * account is refused at the door whatever the channel.
 */
final class AccountState
{
    public static function isActive(Authenticatable $user): bool
    {
        if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            return false;
        }

        $blocked = method_exists($user, 'getAttribute') ? $user->getAttribute('is_blocked') : null;

        return ! (bool) $blocked;
    }
}
