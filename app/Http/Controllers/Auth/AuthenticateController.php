<?php

namespace App\Http\Controllers\Auth;

use App\Helpers\ResponseServer;
use App\Http\Controllers\Actions\SendUserOtp;
use App\Http\Controllers\Controller;
use App\Http\Controllers\GenerateLinkController;
use App\Http\Requests\LoginUserRequest;
use App\Http\Resources\LanguageResource;
use App\Models\Language;
use App\Models\User;
use BenBjurstrom\Otpz\Exceptions\OtpThrottleException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AuthenticateController extends Controller
{
    /**
     * Handle an authentication attempt.
     *
     * Order of checks after the credentials are accepted:
     *  1. role expected by the route (`expected_role` default: user / admin), same
     *     failure response as a wrong password so nothing about the account leaks;
     *  2. email verified, otherwise the guard is logged out again;
     *  3. second factor: for OTP-enabled accounts the per-login flag
     *     `otp_status_auth` is reset and a code is sent; every protected route stays
     *     closed by EnsureOtpIsVerified until OtpController::verifyOtp succeeds.
     */
    public function login(LoginUserRequest $request)
    {
        $credentials = $request->only(['email', 'password']);
        $rememberMe = (bool) $request->boolean('remember_me');

        // remember_me as 2nd arg provisions Laravel's native long-lived remember
        // cookie, so a wiped session store does not force a re-login.
        if (! Auth::attempt($credentials, $rememberMe)) {
            return ResponseServer::loginFailed();
        }

        /** @var User $user */
        $user = Auth::user();

        $expectedRole = $request->route('expected_role');
        if (is_string($expectedRole) && $expectedRole !== '' && ! $user->hasRole($expectedRole)) {
            $this->abandonLogin($request);

            return ResponseServer::loginFailed();
        }

        if (! $user->hasVerifiedEmail()) {
            $this->abandonLogin($request);

            return ResponseServer::emailVerifyFailed(false);
        }

        // Session fixation guard: a fresh session id before any auth-bearing data.
        if ($request->hasSession()) {
            $request->session()->regenerate();
            $request->session()->regenerateToken();
        }

        activity()->event('login')->causedBy($user)->log('logged in');

        if ($user->getOtpEnabledAttribute()) {
            // A new login always requires a new code, whatever happened last time.
            $user->forceFill(['otp_status_auth' => 0])->save();

            try {
                $otp = (new SendUserOtp)->handle($user->email, $rememberMe);
            } catch (OtpThrottleException $e) {
                return ResponseServer::OtpThrottleError($e->getMessage());
            }

            return ResponseServer::loginSucessOTP($user, $request, $rememberMe, $otp->id, $user->id);
        }

        $this->associate($user->id);

        return ResponseServer::loginSucessOTP($user, $request, $rememberMe, null, null);
    }

    /**
     * Undo Auth::attempt() when a post-credential check fails, so no session
     * survives a refused login.
     */
    private function abandonLogin(Request $request): void
    {
        Auth::guard()->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }

    public function associate($userId)
    {
        /** @var User $user */
        $user = User::findOrFail($userId);
        $getAppLanguage = app()->getLocale();
        $newLanguageId = Language::where('code', $getAppLanguage)->value('id');

        if ($user->languages()->where('languages.id', $newLanguageId)->exists()) {
            $userlanguage = new LanguageResource($user->languages()->first());

            return response()->json([
                'message' => __('language.already_associated'),
                'language' => $userlanguage->code,
            ], 200);
        }

        $user->languages()->detach();
        $user->languages()->attach($newLanguageId, [
            'is_preferred' => true,
        ]);

        return response()->json([
            'message' => __('language.message'),
        ], 200);
    }

    /**
     * Logout a user connected.
     */
    public function logout(Request $request)
    {
        return ResponseServer::logoutSucess($request);
    }

    public function status()
    {
        return ResponseServer::status();
    }

    /**
     * Always answers the same way: whether the address exists, is already
     * verified or receives a new link must not be observable (VULN-016).
     */
    public function resendVerificationEmail(Request $request)
    {
        $request->validate(['email' => 'required|email']);

        $user = User::where('email', $request->input('email'))->first();

        if ($user && ! $user->hasVerifiedEmail()) {
            GenerateLinkController::sendEmailVerify($user, app()->getLocale());
        }

        return ResponseServer::ResenderemailVerifySuccess(true);
    }
}
