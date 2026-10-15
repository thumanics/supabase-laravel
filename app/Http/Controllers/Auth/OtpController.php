<?php

namespace App\Http\Controllers\Auth;

use App\Helpers\ResponseServer;
use App\Http\Controllers\Actions\SendUserOtp;
use App\Http\Controllers\Controller;
use BenBjurstrom\Otpz\Enums\OtpStatus;
use BenBjurstrom\Otpz\Exceptions\OtpThrottleException;
use BenBjurstrom\Otpz\Models\Otp;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * Second factor. Every operation is bound to the AUTHENTICATED user: a code can
 * only be (re)sent to, or verified for, the account that owns the session.
 * Before 2026-09-04 any `otp_id` was accepted, which let one user reset another
 * user's attempt counter and brute-force their code (security audit, VULN-007).
 */
class OtpController extends Controller
{
    private const MAX_ATTEMPTS = 3;

    /**
     * Send a fresh code to the authenticated user. The `otp_id` the front still
     * sends is ignored on purpose; previous codes are superseded by CreateOtp and
     * the per-user creation thresholds (config otpz.limits) apply.
     */
    public function sendOtp(Request $request)
    {
        $user = $request->user();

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
        $user->forceFill(['otp_status_auth' => 1])->save();

        if ($request->hasSession()) {
            $request->session()->regenerate();
        }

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
            // current session out; the next login will require a code.
            $user->forceFill(['otp_status_auth' => 1])->save();

            // Translated status word (the French one was injected into every
            // language: "Two-factor authentication has been activée...").
            $status = __($enabled ? 'auth.otp_status_enabled' : 'auth.otp_status_disabled');

            return ResponseServer::successEnabled(__('auth.otp_toggle', ['status' => $status]));
        } catch (\Throwable $e) {
            Log::error('OTP toggle failed', ['exception' => $e]);

            return ResponseServer::errorOTP(__('auth.error'), 500);
        }
    }
}
