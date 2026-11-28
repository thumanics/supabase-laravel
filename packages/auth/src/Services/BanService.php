<?php

namespace SupabaseLaravel\Auth\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Auth\Events\UserBanned;
use SupabaseLaravel\Auth\Events\UserUnbanned;
use SupabaseLaravel\Auth\Support\ServiceRole;

/**
 * Temporary bans, after Supabase `auth.admin.updateUserById(id, { ban_duration })`
 * (https://supabase.com/docs/reference/javascript/auth-admin-updateuserbyid):
 * `users.banned_until` is written, every device session of the account is
 * revoked in the same transaction, and the application is told (UserBanned)
 * so it closes what it owns. The ban ends by itself: the gates compare the
 * date with the clock (AccountBan), nothing clears the column.
 */
class BanService
{
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly AuditLogger $audit,
    ) {}

    public function ban(Authenticatable $user, int $minutes, ?Authenticatable $by = null): Carbon
    {
        $until = now()->addMinutes($minutes);

        DB::transaction(function () use ($user, $until, $by): void {
            $this->write($user, ['banned_until' => $until]);
            $revoked = $this->sessions->revokeAll($user, null, 'banned');

            $this->audit->log(AuditLogger::USER_BANNED, $user, null, [
                'by' => ServiceRole::actor($by),
                'until' => $until->toIso8601String(),
                'sessions_revoked' => $revoked,
            ]);
        });

        UserBanned::dispatch($user, $until, $by);

        return $until;
    }

    public function unban(Authenticatable $user, ?Authenticatable $by = null): void
    {
        DB::transaction(function () use ($user, $by): void {
            $this->write($user, ['banned_until' => null]);
            $this->audit->log(AuditLogger::USER_UNBANNED, $user, null, ['by' => ServiceRole::actor($by)]);
        });

        UserUnbanned::dispatch($user, $by);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function write(Authenticatable $user, array $attributes): void
    {
        if ($user instanceof Model) {
            $user->forceFill($attributes)->save();

            return;
        }

        DB::table((string) config('supabase-auth.users_table', 'users'))
            ->where($user->getAuthIdentifierName(), $user->getAuthIdentifier())
            ->update($attributes);
    }
}
