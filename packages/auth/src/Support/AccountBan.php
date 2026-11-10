<?php

namespace SupabaseLaravel\Auth\Support;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;

/**
 * Temporary ban state of an account (`users.banned_until`, Supabase
 * `ban_duration`: https://supabase.com/docs/reference/javascript/auth-admin-updateuserbyid).
 * The ban ends by itself: a date in the past is no ban at all, no job
 * clears the column.
 */
class AccountBan
{
    public static function bannedUntil(Authenticatable $user): ?Carbon
    {
        $value = method_exists($user, 'getAttribute') ? $user->getAttribute('banned_until') : null;

        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof Carbon ? $value : Carbon::parse((string) $value);
    }

    public static function isBanned(Authenticatable $user): bool
    {
        $until = self::bannedUntil($user);

        return $until !== null && $until->isFuture();
    }
}
