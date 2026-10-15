<?php

namespace App\Services;

use App\Models\User;
use BenBjurstrom\Otpz\Enums\OtpStatus;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use SupabaseLaravel\Auth\Facades\AuthSessions;

/**
 * Where the "second factor (OTP) validated" state lives.
 *
 * It is bound to the CREDENTIAL that carries the request, never to the user
 * row: the former `users.otp_status_auth` flag was shared by every device of
 * the account, so validating a code on one browser opened every other session
 * that only knew the password.
 *
 *  - Laravel session (the SPA's credential: Sanctum stateful mode) -> session
 *    key VERIFIED_KEY holding the id of the user who validated a code in THIS
 *    session;
 *  - Sanctum personal access token (Bearer API clients) ->
 *    `personal_access_tokens.otp_verified_at`.
 *
 * A login always starts unverified (reset after the session id is
 * regenerated) and logout invalidates the session, so every new login and
 * every other device needs its own code. Accounts without OTP are never
 * pending.
 */
class SecondFactorSession
{
    /** Session key: id of the user who validated the OTP in this session. */
    public const VERIFIED_KEY = 'auth.otp_verified_user_id';

    /** Wrong guesses allowed per code (OtpController::verifyOtp). */
    public const MAX_ATTEMPTS = 3;

    /**
     * True when the account has OTP enabled and the credential of this request
     * has not validated a code yet.
     */
    public static function isPending(Request $request, User $user): bool
    {
        // Accounts with a verified MFA factor (TOTP...) enrolled through
        // packages/auth are gated too: their session must reach aal2.
        $mfaRequired = $user->getOtpEnabledAttribute()
            || $request->attributes->get('auth.mfa_required') === true;

        if (! $mfaRequired) {
            return false;
        }

        return ! self::isVerified($request, $user);
    }

    public static function isVerified(Request $request, User $user): bool
    {
        // Device session (packages/auth) already at aal2: the second factor
        // was verified for THIS session or token (TOTP, recovery code, or the
        // e-mail code below, which elevates it as well).
        if ($request->attributes->get('auth.aal') === 'aal2') {
            return true;
        }

        $token = self::currentPersonalToken($user);
        if ($token !== null) {
            return $token->otp_verified_at !== null;
        }

        return $request->hasSession()
            && (int) $request->session()->get(self::VERIFIED_KEY) === (int) $user->getKey();
    }

    /**
     * Called by a successful login, right after the session id is regenerated
     * (regenerate() keeps the session data): the new login starts unverified.
     */
    public static function reset(Request $request): void
    {
        if ($request->hasSession()) {
            $request->session()->forget(self::VERIFIED_KEY);
        }
    }

    /**
     * The code was accepted (or the user enabled OTP from this very session):
     * mark the credential of this request as verified.
     */
    public static function markVerified(Request $request, User $user): void
    {
        if ($request->hasSession()) {
            $request->session()->put(self::VERIFIED_KEY, $user->getKey());
        }

        $token = self::currentPersonalToken($user);
        if ($token !== null) {
            $token->forceFill(['otp_verified_at' => now()])->save();
        }

        AuthSessions::elevateCurrent($request, 'email');
    }

    /**
     * Id of the code the OTP page can still verify (ACTIVE, unexpired, attempts
     * left), or null: the page then asks for a new one (send-otp). Used e.g.
     * after a reload, or for a second login inside the resend throttle window.
     */
    public static function usableOtpId(User $user): ?string
    {
        $otp = $user->otps()
            ->where('status', OtpStatus::ACTIVE)
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->where('created_at', '>=', now()->subMinutes((int) config('otpz.expiration', 5)))
            ->latest('created_at')
            ->first();

        return $otp ? (string) $otp->getKey() : null;
    }

    /**
     * The real token authenticating this request, if any (null for a session /
     * TransientToken, and for the in-memory token of Sanctum::actingAs).
     */
    private static function currentPersonalToken(User $user): ?PersonalAccessToken
    {
        $token = $user->currentAccessToken();

        return $token instanceof PersonalAccessToken && $token->exists ? $token : null;
    }
}
