<?php

namespace App\Http\Controllers\Auth;

use App\Helpers\ResponseServer;
use App\Http\Controllers\Actions\SendUserOtp;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SecondFactorSession;
use BenBjurstrom\Otpz\Enums\OtpStatus;
use BenBjurstrom\Otpz\Exceptions\OtpThrottleException;
use BenBjurstrom\Otpz\Models\Otp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use SupabaseLaravel\Auth\Models\MfaFactor;
use SupabaseLaravel\Auth\Services\MfaService;
use SupabaseLaravel\Auth\Settings\AuthSettings;

/**
 * Second factor. Every operation is bound to the AUTHENTICATED user: a code can
 * only be (re)sent to, or verified for, the account that owns the session.
 * Before 2026-09-04 any `otp_id` was accepted, which let one user reset another
 * user's attempt counter and brute-force their code (security audit, VULN-007).
 */
class OtpController extends Controller
{
    private const MAX_ATTEMPTS = SecondFactorSession::MAX_ATTEMPTS;

    /**
     * Send a fresh code to the authenticated user. The `otp_id` the front still
     * sends is ignored on purpose; previous codes are superseded by CreateOtp and
     * the per-user creation thresholds (config otpz.limits) apply.
     */
    public function sendOtp(Request $request)
    {
        $user = $request->user();

        if (! self::emailFactorEnabled($user)) {
            return ResponseServer::emailOtpNotEnabled();
        }

        try {
            $newOtp = (new SendUserOtp)->handle($user->email);

            return ResponseServer::OtpSentSuccess($newOtp->id);
        } catch (OtpThrottleException $e) {
            return ResponseServer::OtpThrottleError($e->getMessage());
        } catch (\Throwable $e) {
            Log::error('OTP sending failed', ['user_id' => $user->id, 'exception' => $e]);

            return ResponseServer::serverError();
        }
    }

    public function verifyOtp(Request $request)
    {
        // otps.id is a UUID: the former `integer` rule and (int) cast rejected
        // every real code, so the second factor could never be validated.
        $request->validate([
            'otp_id' => 'required|string|max:64',
            'code' => 'required|string|max:16',
        ]);

        $user = $request->user();

        if (! self::emailFactorEnabled($user)) {
            return ResponseServer::emailOtpNotEnabled();
        }

        /** @var Otp|null $otp */
        $otp = Otp::query()
            ->where('id', (string) $request->input('otp_id'))
            ->where('user_id', $user->id)
            ->first();

        if (! $otp || $otp->status !== OtpStatus::ACTIVE) {
            return ResponseServer::OtpNotFound();
        }

        $expiresAt = $otp->created_at->copy()->addMinutes((int) config('otpz.expiration', 5));
        if ($expiresAt->isPast()) {
            $otp->forceFill(['status' => OtpStatus::EXPIRED])->save();

            return ResponseServer::OtpNotFound();
        }

        if ($otp->attempts >= self::MAX_ATTEMPTS) {
            return ResponseServer::TooManyOtpAttempts();
        }

        if (! Hash::check((string) $request->input('code'), $otp->code)) {
            $otp->increment('attempts');

            if ($otp->attempts >= self::MAX_ATTEMPTS) {
                $otp->forceFill(['status' => OtpStatus::ATTEMPTED])->save();
            }

            return ResponseServer::InvalidOtp(max(0, self::MAX_ATTEMPTS - $otp->attempts));
        }

        $otp->forceFill(['status' => OtpStatus::USED])->save();

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

        // Second factor validated for THIS session (or token) only: the other
        // devices / logins stay closed by EnsureOtpIsVerified until they enter
        // their own code.
        SecondFactorSession::markVerified($request, $user);

        return ResponseServer::OtpSuccess(true);
    }

    public function toggleOtp(Request $request)
    {
        $request->validate(['otp_enabled' => 'required|boolean']);

        try {
            $user = $request->user();
            $enabled = $request->boolean('otp_enabled');
            $user->toggleOtp($enabled);
            // Enabling OTP from an already authenticated session must not lock the
            // current session out; the next login and the other open sessions
            // of the account will require a code.
            if ($enabled) {
                SecondFactorSession::markVerified($request, $user);
            }

            // Translated status word (the French one was injected into every
            // language: "Two-factor authentication has been activée...").
            $status = __($enabled ? 'auth.otp_status_enabled' : 'auth.otp_status_disabled');

            return ResponseServer::successEnabled(__('auth.otp_toggle', ['status' => $status]));
        } catch (\Throwable $e) {
            Log::error('OTP toggle failed', ['exception' => $e]);

            return ResponseServer::errorOTP(__('auth.error'), 500);
        }
    }

    /**
     * The e-mailed code is a second factor of the accounts that chose it
     * (users.otp_enabled, or an e-mail factor of packages/auth) only. An
     * account gated by an authenticator app alone must not reach aal2 with
     * a code sent to its mailbox: that would downgrade the factor it
     * enrolled to "password + mailbox" (Supabase offers no such fallback;
     * recovery codes are the way out).
     */
    private static function emailFactorEnabled(User $user): bool
    {
        if ($user->getOtpEnabledAttribute()) {
            return true;
        }

        // "MFA required for administrators": the e-mailed code is the factor
        // of an administrator that enrolled none (same condition as
        // AuthenticateController::login). One that enrolled an authenticator
        // falls through to the e-mail factor check below.
        if (app(AuthSettings::class)->mfaRequiredFor($user) && ! app(MfaService::class)->hasVerifiedFactor($user)) {
            return true;
        }

        return MfaFactor::query()
            ->where('user_id', $user->getKey())
            ->where('type', MfaFactor::TYPE_EMAIL)
            ->where('status', MfaFactor::STATUS_VERIFIED)
            ->exists();
    }
}
