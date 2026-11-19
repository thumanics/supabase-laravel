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
use App\Services\SecondFactorSession;
use App\Services\SessionLogin;
use BenBjurstrom\Otpz\Exceptions\OtpThrottleException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use SupabaseLaravel\Auth\Services\MfaService;
use SupabaseLaravel\Auth\Settings\AuthSettings;
use SupabaseLaravel\Auth\Support\AccountBan;

class AuthenticateController extends Controller
{
    /**
     * Handle an authentication attempt.
     *
     * Order of checks after the credentials are accepted:
     *  1. role expected by the route (`expected_role` default: user / admin), same
     *     failure response as a wrong password so nothing about the account leaks;
     *  2. email verified, otherwise the guard is logged out again;
     *  2b. not temporarily banned (403 `user_banned`), same undo;
     *  3. second factor: a new login always starts with the second factor NOT
     *     validated for this session (SecondFactorSession) and, for OTP-enabled
     *     accounts, a code is sent; every protected route stays closed by
     *     EnsureOtpIsVerified until OtpController::verifyOtp succeeds.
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

        // A blocked account: said only to who knows its password, and only
        // here, behind the login limiter and the CAPTCHA (the middleware used
        // to check the password itself, before both: an unthrottled oracle).
        if ($user->isBlocked()) {
            $this->abandonLogin($request);

            return response()->json(['message' => __('user.message_blocked'), 'is_blocked' => true], 403);
        }

        if (! $user->hasVerifiedEmail()) {
            $this->abandonLogin($request);

            return ResponseServer::emailVerifyFailed(false);
        }

        // Temporary ban (users.banned_until, packages/auth): refused with its
        // own error until the date passes. Checked after the password, so the
        // ban of an account is only told to who knows its credentials.
        if (AccountBan::isBanned($user)) {
            $this->abandonLogin($request);

            return response()->json(AccountBan::refusal($user), 403);
        }

        // Session fixation guard: a fresh session id before any auth-bearing data.
        if ($request->hasSession()) {
            $request->session()->regenerate();
            $request->session()->regenerateToken();
        }
        // regenerate() keeps the session data: a new login always starts with
        // the second factor not validated, and without the password stamp of a
        // previous account (see SessionLogin: it made the first request after
        // the login 401).
        SecondFactorSession::reset($request);
        SessionLogin::forgetPreviousLogin($request);

        activity()->event('login')->causedBy($user)->log('logged in');

        // "MFA required for administrators" (packages/auth settings): an
        // administrator without any second factor of its own gets the e-mailed
        // code, like an account with OTP enabled.
        $emailCode = $user->getOtpEnabledAttribute()
            || (app(AuthSettings::class)->mfaRequiredFor($user) && ! app(MfaService::class)->hasVerifiedFactor($user));

        if ($emailCode) {
            try {
                $otpId = (new SendUserOtp)->handle($user->email, $rememberMe)->id;
            } catch (OtpThrottleException) {
                // New login right after another one (otpz.limits): the code
                // already e-mailed stays usable; otherwise the OTP page asks
                // for a new one. Answering 429 here left a logged-in session
                // behind a failed-looking login.
                $otpId = SecondFactorSession::usableOtpId($user);
            }

            return ResponseServer::loginSucessOTP($user, $request, $rememberMe, $otpId, $user->id);
        }

        // Authenticator app (packages/auth verified factor): the session is
        // gated as well (otp_pending on /api/authenticate), the login says so
        // and the front goes straight to the second-factor page (/mfa).
        if (app(MfaService::class)->hasVerifiedFactor($user)) {
            return ResponseServer::loginSucessOTP($user, $request, $rememberMe, null, $user->id);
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
