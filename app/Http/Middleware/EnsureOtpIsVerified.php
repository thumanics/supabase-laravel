<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Second-factor gate.
 *
 * `users.otp_status_auth` is the per-login OTP state: reset to 0 by
 * AuthenticateController::login for accounts with OTP enabled, set to 1 by
 * OtpController::verifyOtp once a code for THAT user is accepted, and reset to 0
 * on logout. Until it is 1 an OTP-enabled account may only reach the routes
 * declared outside this gate (send-otp, verify-otp, logout, /authenticate).
 *
 * Before 2026-09-04 nothing checked this flag, so a password alone opened every
 * endpoint and the OTP screen was purely cosmetic (security audit, VULN-007).
 */
class EnsureOtpIsVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! $user->getOtpEnabledAttribute()) {
            return $next($request);
        }

        if ($user->getOtpEnabledAuth()) {
            return $next($request);
        }

        return response()->json([
            'message' => __('auth.otp_required'),
            'otp_required' => true,
        ], 403);
    }
}
