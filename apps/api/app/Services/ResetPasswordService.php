<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use SupabaseLaravel\Auth\Services\SessionManager;
use Throwable;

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

        if (! $record || ! $this->tokenMatches((string) $token, (string) $record->token)) {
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
     * Tokens are stored hashed. A legacy row holding a clear-text token (issued
     * before hashing was introduced) is not a bcrypt hash: Hash::check() throws
     * on it (hashing.bcrypt.verify), which surfaced as a 500. Treat it as invalid.
     */
    private function tokenMatches(string $token, string $storedHash): bool
    {
        if ($token === '' || $storedHash === '') {
            return false;
        }

        try {
            return Hash::check($token, $storedHash);
        } catch (Throwable) {
            return false;
        }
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

        // The sessions of packages/auth too, with their refresh tokens (valid
        // 30 days): a stolen one kept working after the owner changed the
        // password. The session making the change, if any, is kept.
        $sessions = app(SessionManager::class);
        $sessions->revokeAll($user, $sessions->current(request())?->id, 'password_changed');
    }

    public function deleteToken($email): void
    {
        DB::table('password_reset_tokens')
            ->where('email', $email)
            ->delete();
    }
}
