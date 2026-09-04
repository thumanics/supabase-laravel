<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class ResetPasswordService
{
    /**
     * @return 'valid'|'invalid'|'expired'
     */
    public function validateToken($email, $token): string
    {
        $record = DB::table('password_reset_tokens')
            ->where('email', $email)
            ->orderByDesc('created_at')
            ->first();

        if (! $record || ! Hash::check((string) $token, (string) $record->token)) {
            return 'invalid';
        }

        // Minutes, as the config key name says. The previous code passed the
        // value to addHour(), which turned 180 minutes into 180 hours.
        $minutes = (int) config('app.time_expiration_token', 180);

        if (now()->parse($record->created_at)->addMinutes($minutes)->isPast()) {
            return 'expired';
        }

        return 'valid';
    }

    /**
     * Change the password and cut every other access: API tokens are deleted,
     * and the session-bound password hash used by Sanctum's AuthenticateSession
     * invalidates the other browser sessions on their next request.
     */
    public function updateUserPassword(User $user, string $password): void
    {
        $user->password = Hash::make($password);
        $user->save();

        $user->tokens()->delete();
    }

    public function deleteToken($email): void
    {
        DB::table('password_reset_tokens')
            ->where('email', $email)
            ->delete();
    }
}
