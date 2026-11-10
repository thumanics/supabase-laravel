<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Authorization;

use DateTimeInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Support\Carbon;

/**
 * Account checks shared by the default authorizers: a realtime subscription
 * outlives the request that authorised it, so a blocked, banned or unverified
 * account is refused at the door whatever the channel.
 */
final class AccountState
{
    public static function isActive(Authenticatable $user): bool
    {
        if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            return false;
        }

        if (! method_exists($user, 'getAttribute')) {
            return true;
        }

        if ((bool) $user->getAttribute('is_blocked')) {
            return false;
        }

        // Temporary ban of packages/auth (users.banned_until): over by itself
        // once the date is past.
        $bannedUntil = $user->getAttribute('banned_until');

        if ($bannedUntil === null || $bannedUntil === '') {
            return true;
        }

        // Carbon::now() so a frozen clock (tests) is honoured.
        $until = $bannedUntil instanceof DateTimeInterface ? Carbon::instance($bannedUntil) : Carbon::parse((string) $bannedUntil);

        return ! $until->greaterThan(Carbon::now());
    }
}
