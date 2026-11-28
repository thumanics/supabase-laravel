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
    public const CODE = 'user_banned';

    public static function bannedUntil(Authenticatable $user): ?Carbon
    {
        $value = method_exists($user, 'getAttribute') ? $user->getAttribute('banned_until') : null;

        if ($value === null || $value === '') {
            return null;
        }

        return $value instanceof Carbon ? $value : Carbon::parse((string) $value);
    }

    /**
     * Body of the 403 answered to a banned account, everywhere.
     *
     * @return array{message: string, code: string, banned_until: string|null}
     */
    public static function refusal(Authenticatable $user): array
    {
        $until = self::bannedUntil($user);

        return [
            'message' => (string) __('supabase-auth::auth.user_banned', [
                'until' => $until?->copy()->timezone((string) config('app.timezone', 'UTC'))->format('Y-m-d H:i') ?? '',
            ]),
            'code' => self::CODE,
            'banned_until' => $until?->toIso8601String(),
        ];
    }

    /**
     * A soft-deleted account (Users::isDeleted) stays banned whatever
     * `banned_until` says.
     */
    public static function isBanned(Authenticatable $user): bool
    {
        if (Users::isDeleted($user)) {
            return true;
        }

        $until = self::bannedUntil($user);

        return $until !== null && $until->isFuture();
    }
}
