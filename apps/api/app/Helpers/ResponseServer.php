<?php

namespace App\Helpers;

use App\Events\UserNotificationCountUpdated;
use App\Http\Middleware\ExtendSessionForRememberedUsers;
use App\Http\Resources\AppSettingsResource;
use App\Http\Resources\RegisterUserResource;
use App\Notifications\UserSpecificNotification;
use App\Services\Impersonation\ImpersonationManager;
use App\Services\SecondFactorSession;
use App\Services\SessionLogin;
use Illuminate\Http\JsonResponse;
use Illuminate\Session\CacheBasedSessionHandler;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

class ResponseServer
{
    public static function registerUserResponse($user): JsonResponse
    {
        return response()->json([
            'message' => __('auth.register_success'),
            'mailmessage' => __('auth.email_verify_message'),
            'user' => new RegisterUserResource($user),
        ], 201);
    }

    public static function loginSucessOTP($user, $request, $rememberMe, $otpId, $useId): JsonResponse
    {
        $email_verified = $request->user()->hasVerifiedEmail();
        $SESSION_NORMAL = $user->session_normal;
        $SESSION_LIFETIME = $user->session_expiration;

        $extendedSession = (bool) $rememberMe;
        $timeExpiration = $extendedSession ? $SESSION_LIFETIME : $SESSION_NORMAL;
        $user->session_user_second = $timeExpiration;
        $user->save();

        // Override THIS request's session lifetime so the session cookie set by
        // StartSession on terminate (and the cache TTL written to the handler) match
        // the per-user duration — not just for Remember Me but for normal logins too,
        // which previously inherited the .env default (SESSION_LIFETIME) and silently
        // downgraded the user to 2-3h regardless of session_normal/session_expiration.
        // The auth_session_minutes marker cookie below carries the same value into
        // every subsequent request via ExtendSessionForRememberedUsers, so the session
        // keeps rolling at the right rate.
        config(['session.lifetime' => $timeExpiration]);

        if ($request->hasSession()) {
            $handler = $request->session()->getHandler();
            if ($handler instanceof CacheBasedSessionHandler) {
                $minutesProperty = new \ReflectionProperty($handler, 'minutes');
                $minutesProperty->setAccessible(true);
                $minutesProperty->setValue($handler, $timeExpiration);
            }
        }

        // SameSite=Lax (not Strict) so the cookies survive cold-start top-level navigations
        // from external origins (email links, bookmarks, browser session restore in
        // Chrome/Firefox/Edge/Safari). Strict drops these on the first request and forces a
        // re-login on every browser restart. Sanctum's CSRF protection (X-XSRF-TOKEN) already
        // covers state-changing requests, so Lax gives no CSRF surface for these auth cookies.
        //
        // Per-user session lifetime marker, set on every login (with or without Remember Me).
        // Value is "<minutes>|<hmac>" (see ExtendSessionForRememberedUsers::signMinutes);
        // the middleware verifies the signature on subsequent requests and applies the
        // minutes as `session.lifetime` before StartSession runs, then re-queues a
        // refreshed cookie so the marker rolls with the user's activity. httpOnly so JS
        // can't read it; the HMAC makes client-side tampering ineffective.
        $lifetimeMarker = Cookie::make(
            ExtendSessionForRememberedUsers::MARKER_COOKIE,
            ExtendSessionForRememberedUsers::signMinutes((int) $timeExpiration),
            $timeExpiration,
            '/',
            null,
            (bool) config('session.secure'),
            true,
            false,
            'lax'
        );

        // $useId is set for every login of an OTP-enabled account ($otpId may be
        // null when a new code could not be sent yet: the OTP page asks again).
        $otpRequired = ! is_null($useId);

        $response = [
            'message' => __('auth.login_success'),
            'otp_required' => $otpRequired,
        ];

        if ($otpRequired) {
            $response['otp_id'] = $otpId;
            $response['user_id'] = $useId;
        }

        return response()->json($response, 200)
            ->cookie($lifetimeMarker);
    }

    public static function loginFailed(): JsonResponse
    {
        return response()->json([
            'message' => __('auth.login_failed'),
        ], 400);
    }

    public static function unauthorization(): JsonResponse
    {
        return response()->json([
            'message' => __('auth.unauthorized'),
        ], 401);
    }

    public static function unauthorizationsignatureRequest(): JsonResponse
    {
        return response()->json([
            'message' => __('auth.link_expired'),
            'valide' => true,

        ], 400);
    }

    public static function logoutSucess($request): JsonResponse
    {
        try {
            // Capture the user BEFORE logging the guard out / invalidating the
            // session: $request->user() may no longer resolve it afterwards.
            $user = $request->user();

            // Log the session guard out (and drop its "remember me" cookie)
            // BEFORE invalidating the session: otherwise the remember cookie
            // logged the user straight back in, and Sanctum's
            // AuthenticateSession stamped this user's password hash into the
            // fresh session, so the next account logging in from this browser
            // got a 401 on its first request.
            SessionLogin::endOnThisDevice();

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
            $user->tokens()->delete(); // Revoke all tokens associated with the user
            $user->otp_status_auth = 0;
            $user->save();
            activity()->event('logout')->causedBy($user)->log('logged out');

            // Attach forget cookies directly to the response so they work for
            // Bearer-token clients too (the queued-cookie path only fires inside
            // the stateful SPA pipeline). The lifetime marker MUST be forgotten or
            // the next anonymous request keeps extending the session lifetime via
            // ExtendSessionForRememberedUsers.
            return response()->json([
                'message' => __('auth.logout_success'),
            ], 200)
                ->cookie(Cookie::forget('jwt'))
                ->cookie(Cookie::forget(ExtendSessionForRememberedUsers::MARKER_COOKIE));
        } catch (\Exception $e) {
            return self::unauthorization();
        }
    }

    public static function logoutAdminSucess($request): JsonResponse
    {
        try {
            $user = $request->user();
            // See logoutSucess: the session guard first.
            SessionLogin::endOnThisDevice();

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
            $user->tokens()->delete(); // Revoke all tokens associated with the user
            $user->save();
            activity()->event('logout')->causedBy($user)->log('logged out');

            return response()->json([
                'message' => __('auth.logout_success'),
            ], 200)->withCookie(cookie()->forget('jwt'));
        } catch (\Exception $e) {
            return self::unauthorization();
        }
    }

    public static function emailVerifySuccess($email_verified): JsonResponse
    {
        return response()->json([
            'message' => __('auth.email_verify_success'),
            'email_verified' => $email_verified,
        ], 200);
    }

    public static function emailVerifyFailed($email_verified = false): JsonResponse
    {
        return response()->json([
            'message' => __('auth.email_verify_failed'),
            'email_verified' => $email_verified,
        ], 400);
    }

    public static function ResetSuccess(): JsonResponse
    {
        return response()->json([
            'message' => __('auth.reset_password_success'),
        ], 200);
    }

    /**
     * Forgot password: the link was SENT (or would have been, for an unknown
     * address); ResetSuccess() said "Password reset successfully" although
     * nothing had been reset.
     */
    public static function resetLinkSent(): JsonResponse
    {
        return response()->json([
            'message' => __('auth.reset_link_sent'),
        ], 200);
    }

    public static function UserNotFound(): JsonResponse
    {
        return response()->json([
            'message' => __('auth.not_found'),
        ], 400);
    }

    public static function emailVerifyExist($email_verified): JsonResponse
    {
        return response()->json([
            'message' => __('auth.email_verify_exist'),
            'email_verified' => $email_verified,
        ], 200);
    }

    public static function ResenderemailVerifySuccess($email_verified): JsonResponse
    {
        return response()->json([
            'message' => __('auth.email_verify_resender_success'),
            'email_verified' => $email_verified,
        ], 200);
    }

    public static function invalidToken()
    {
        return response()->json([
            'message' => __('auth.invalid_token'),
            'success' => false,
        ], 422);
    }

    public static function expiredToken()
    {
        return response()->json([
            'message' => __('auth.expired_token'),
            'success' => false,
        ], 422);
    }

    public static function passwordResetSuccess()
    {
        return response()->json([
            'message' => __('auth.password_reset_success'),
            'success' => true,
        ], 200);
    }

    /**
     * Réponse pour un OTP non trouvé.
     *
     * @return JsonResponse
     */
    public static function OtpNotFound()
    {
        return response()->json([
            'message' => __('auth.otp_not_found'),
            'success' => false,
        ], 404); // Code HTTP 404 : Not Found
    }

    /**
     * The e-mailed code is not a second factor of this account (no OTP
     * setting, no e-mail factor): an authenticator app gates it instead.
     * 403 without `otp_required`, so the web client shows the message
     * instead of going to the OTP page again.
     */
    public static function emailOtpNotEnabled(): JsonResponse
    {
        return response()->json([
            'message' => __('auth.email_otp_not_enabled'),
            'success' => false,
            'email_otp_enabled' => false,
        ], 403);
    }

    /**
     * Réponse pour un nombre excessif de tentatives OTP.
     *
     * @return JsonResponse
     */
    public static function TooManyOtpAttempts()
    {
        return response()->json([
            'message' => __('auth.otp_too_many_attempts'),
            'success' => false,
            'attempts_exceeded' => true, // Indique que le nombre maximal de tentatives a été atteint
        ], 429); // Code HTTP 429 : Too Many Requests
    }

    /**
     * Réponse pour un OTP valide.
     *
     * @param  bool  $userStatus  Le statut de l'utilisateur (true ou false).
     * @return JsonResponse
     */
    public static function OtpSuccess($userStatus)
    {
        return response()->json([
            'message' => __('auth.otp_verified'),
            'success' => true,
            'user_status' => $userStatus, // Statut de l'utilisateur (par exemple, actif ou inactif)
        ], 200); // Code HTTP 200 : OK
    }

    /**
     * Réponse pour un OTP invalide.
     *
     * @param  int  $remainingAttempts  Le nombre de tentatives restantes.
     * @return JsonResponse
     */
    public static function InvalidOtp($remainingAttempts)
    {
        return response()->json([
            'message' => __('auth.otp_invalid_attempts', ['remainingAttempts' => $remainingAttempts]),
            'success' => false,
            'remaining_attempts' => $remainingAttempts,
        ], 401);
    }

    /**
     * Réponse pour une limitation de taux (throttling).
     *
     * @param  string  $message  Le message d'erreur.
     * @return JsonResponse
     */
    public static function OtpThrottleError($message)
    {
        return response()->json([
            'message' => $message,
            'success' => false,
            'throttle_error' => true, // Indique que l'erreur est due à une limitation de taux
        ], 429); // Code HTTP 429 : Too Many Requests

    }

    public static function status()
    {
        $user = Auth::user();

        // The /authenticate endpoint is intentionally public so unauthenticated
        // callers get 200 + {status: false} rather than 401 — frontend guards
        // branch on response.status instead of catching HTTP errors.
        if (! $user) {
            return response()->json([
                'status' => false,
                'user' => null,
                'otp_required' => false,
                'otp_pending' => false,
                'otp_id' => null,
                'status_otp' => false,
                'otp_status_auth' => false,
                'aal' => null,
                'mfa_required' => false,
                'menu' => null,
                'impersonation' => app(ImpersonationManager::class)->summary(),
            ]);
        }

        $otpEnabled = (bool) $user->getOtpEnabledAttribute();
        $otpPending = SecondFactorSession::isPending(request(), $user);
        // Second factor validated by THIS session / token (no longer the shared
        // user-row flag nor "the latest code of the account was used").
        $otpVerified = $otpEnabled && ! $otpPending;

        // Authenticator assurance level of THIS session (set on the request by
        // packages/auth) and whether the account must reach aal2 (e-mail OTP
        // setting or a verified MFA factor). Read by the Angular AuthClient, so
        // its guards need no second call to /auth/v1/user.
        $aal = request()->attributes->get('auth.aal') === 'aal2' ? 'aal2' : 'aal1';
        $mfaRequired = $otpEnabled || request()->attributes->get('auth.mfa_required') === true;

        if ($otpPending) {
            // Code not entered yet: only what the OTP page (and the guards that
            // run around it) need. No profile, permissions or menus for a
            // caller that only knows the password.
            return response()->json([
                'status' => true,
                'user' => [
                    'first_name' => $user->first_name,
                    'last_name' => $user->last_name,
                    'is_blocked' => (bool) $user->is_blocked,
                    'roles' => $user->roles->map(fn ($role) => ['name' => $role->name])->values(),
                ],
                'otp_required' => true,
                'otp_pending' => true,
                'otp_id' => SecondFactorSession::usableOtpId($user),
                'status_otp' => false,
                'otp_status_auth' => false,
                'aal' => $aal,
                'mfa_required' => true,
                'menu' => null,
            ]);
        }

        return response()->json([
            'status' => true,
            'user' => $user->getUserInfo(),
            // `otp_required` keeps its meaning "OTP enabled on the account" (read
            // by the settings toggle); `otp_pending` says the code is awaited.
            'otp_required' => $otpEnabled,
            'otp_pending' => false,
            'otp_id' => null,
            'status_otp' => $otpVerified,
            'otp_status_auth' => $otpVerified,
            'aal' => $aal,
            'mfa_required' => $mfaRequired,
            'menu' => $user->getMenu(),
            // Studio > Voir en tant que: {active, user, expires_at} (the user above is then the viewed account).
            'impersonation' => app(ImpersonationManager::class)->summary(),
        ]);
    }

    /**
     * Réponse pour un OTP envoyé avec succès.
     *
     * @param  int  $otpId  L'identifiant de l'OTP généré.
     * @return JsonResponse
     */
    public static function OtpSentSuccess($otpId)
    {
        return response()->json([
            'message' => __('auth.otp_sent'),
            'otp_id' => $otpId,
            'success' => true,
        ], 200); // Code HTTP 200 : OK
    }

    /**
     * Réponse pour une erreur serveur (500).
     *
     * @param  string  $message  Le message d'erreur (optionnel).
     */
    public static function serverError(string $message = ''): JsonResponse
    {
        return response()->json([
            'message' => $message ?: __('auth.server_error'),
            'success' => false,
            'error_code' => 'SERVER_ERROR', // Code d'erreur personnalisé (optionnel)
        ], 500); // Code HTTP 500 : Internal Server Error
    }

    public static function successEnabled(string $message = '')
    {
        return response()->json([
            'success' => true,
            'message' => $message,
        ]);
    }

    public static function errorOTP(string $message, int $code = 400, $errors = null)
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => $errors,
        ], $code);
    }

    public static function handleMaxPaginationLimitExceededException($limit)
    {
        return response()->json([
            'success' => false,
            'message' => __('pagination.limit_exceeded', ['limit' => $limit]),
        ], 400); // Vous pouvez ajouter un code HTTP approprié (400 Bad Request par exemple)
    }

    /**
     * Answers a missing route or an unresolved route-model binding.
     *
     * Two things were wrong here until 2026-09-04 and both were platform-wide:
     * no status code was passed, so every "not found" left with HTTP 200 and no
     * client could tell it apart from a success; and the raw exception message
     * was echoed back, which for a binding failure names the Eloquent model and
     * the id that was looked up.
     */
    public static function notFoundHttpException($e): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => __('query.no_results'),
        ], 404);
    }

    /**
     * Réponse pour des paramètres mis à jour avec succès
     *
     * @param  string  $siteName
     * @param  string|null  $siteDescription
     * @param  string|null  $siteLogoPath
     * @param  bool  $siteActive
     */
    public static function settingsUpdatedSuccess($settings): JsonResponse
    {
        $user = Auth::user();
        $message_content = __('settings.update_success');
        $data = [
            'setting' => new AppSettingsResource($settings),
            'message' => $message_content,
            'notification_type' => 'setting',
        ];
        $user->notify(new UserSpecificNotification($user, $data));
        event(new UserNotificationCountUpdated($user, $user->unreadNotifications()->count()));

        return response()->json([
            'message' => $message_content,
            'data' => new AppSettingsResource($settings),
        ]);
    }

    /**
     * Réponse pour la récupération des paramètres du site avec message
     *
     * @param  string  $siteName
     * @param  string|null  $siteDescription
     * @param  string|null  $siteLogoPath
     * @param  bool  $siteActive
     */
    public static function getSettingsResponse($settings): JsonResponse
    {
        return response()->json(new AppSettingsResource($settings), 200);
    }

    public static function errorChangePassword(string $message, int $statusCode = 400, ?array $errors = null): JsonResponse
    {
        $response = [
            'success' => false,
            'message' => $message,
            'status' => $statusCode,
            'timestamp' => now()->toDateTimeString(),
        ];

        if ($errors) {
            $response['errors'] = $errors;
        }

        return response()->json($response, $statusCode);
    }
}
