<?php

namespace App\Http\Middleware;

use App\Services\SecondFactorSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Second-factor gate.
 *
 * An account with OTP enabled gets no access through a session / token whose
 * code has not been validated yet (see App\Services\SecondFactorSession):
 * only the routes declared outside this gate (send-otp, verify-otp, logout,
 * /authenticate) answer meanwhile.
 *
 * The state used to be the `users.otp_status_auth` flag, shared by every
 * device of the account: validating a code on one browser opened every other
 * session that only knew the password.
 */
class EnsureOtpIsVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        // A personal access token was created from a fully authenticated
        // session (recent authentication + second factor) and is limited by its scopes.
        if ($request->attributes->has('auth.access_token')) {
            return $next($request);
        }

        if ($user === null || ! SecondFactorSession::isPending($request, $user)) {
            return $next($request);
        }

        return response()->json([
            'message' => __('auth.otp_required'),
            'otp_required' => true,
        ], 403);
    }
}
