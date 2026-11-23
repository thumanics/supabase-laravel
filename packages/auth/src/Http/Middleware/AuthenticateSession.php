<?php

namespace SupabaseLaravel\Auth\Http\Middleware;

use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Contracts\ExternalPrincipal;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Services\AuditLogger;
use SupabaseLaravel\Auth\Services\MfaService;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Settings\AuthSettings;
use SupabaseLaravel\Auth\Support\AccountBan;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs in the `api` group, after Sanctum's stateful pipeline and before the
 * route middleware. For an authenticated request it loads the auth_sessions
 * row, refuses it when revoked / idle too long / past its maximum lifetime
 * (401, the credential is dropped), records the activity and exposes
 * `auth.session_id` / `auth.aal` on the request (team contract).
 *
 * Anonymous requests pass through untouched.
 */
class AuthenticateSession
{
    public function __construct(
        private readonly AuthFactory $auth,
        private readonly SessionManager $sessions,
        private readonly AuditLogger $audit,
        private readonly MfaService $mfa,
        private readonly AuthSettings $settings,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $this->auth->guard('sanctum')->user();

        if ($user === null) {
            return $next($request);
        }

        // The bearer of a third-party token has no account here: no ban, no
        // factor, no device session to look up.
        if ($user instanceof ExternalPrincipal) {
            $request->attributes->set('auth.mfa_required', false);
            $request->attributes->set(SessionManager::ATTRIBUTE_AAL, AuthSession::AAL1);

            return $next($request);
        }

        // Temporary ban (users.banned_until): whatever the credential (cookie,
        // JWT, personal token), the account is refused until the date passes.
        if (AccountBan::isBanned($user)) {
            $refusal = AccountBan::refusal($user);
            $this->dropCredentials($request);

            return response()->json($refusal, 403);
        }

        $request->attributes->set('auth.mfa_required', $this->mfaRequired($user));

        // A scoped personal access token (EnforceAccessToken) authenticates the
        // request alone: no browser session is read, started or bound, even when
        // the request carries a stateful Origin and a cookie, so a token can
        // never pass for a fresh browser authentication.
        if ($request->attributes->get(SessionManager::ATTRIBUTE_ACCESS_TOKEN) !== null) {
            $request->attributes->set(SessionManager::ATTRIBUTE_AAL, AuthSession::AAL1);

            return $next($request);
        }

        $session = $this->sessions->resolve($request);

        if ($session === null) {
            if ($request->hasSession() && $request->session()->isStarted()) {
                // Authenticated browser without a row (store wiped, test
                // actingAs...): open one so the device is listed and governed.
                $session = $this->sessions->start($request, $user, [
                    'kind' => AuthSession::KIND_BROWSER,
                    'idle_minutes' => $this->sessions->idleMinutesFor($user, false),
                ]);
            } else {
                $request->attributes->set(SessionManager::ATTRIBUTE_AAL, AuthSession::AAL1);

                return $next($request);
            }
        }

        if ((int) $session->user_id !== (int) $user->getAuthIdentifier() || ! $session->isUsable()) {
            return $this->reject($request, $session);
        }

        $this->sessions->touch($session);
        $this->sessions->bind($request, $session);
        $this->syncSessionHash($request, $session);

        return $next($request);
    }

    /**
     * The account owns a verified factor (or the legacy e-mail OTP setting),
     * or is an administrator while "MFA required for administrators" is on:
     * its sessions must reach aal2 before the application opens up.
     */
    private function mfaRequired(Authenticatable $user): bool
    {
        if (method_exists($user, 'getOtpEnabledAttribute') && $user->getOtpEnabledAttribute()) {
            return true;
        }

        if ($this->settings->mfaRequiredFor($user)) {
            return true;
        }

        return config('supabase-auth.mfa.enforce_for_verified_factors', true)
            && $this->mfa->hasVerifiedFactor($user);
    }

    /**
     * The row is created before the login regenerates the session id: keep
     * the hash in line with the id the browser actually uses.
     */
    private function syncSessionHash(Request $request, AuthSession $session): void
    {
        if ($session->kind !== AuthSession::KIND_BROWSER || ! $request->hasSession()) {
            return;
        }

        $hash = hash('sha256', $request->session()->getId());
        if ($session->session_hash !== $hash) {
            $session->forceFill(['session_hash' => $hash])->save();
        }
    }

    /**
     * Sign the browser out of this request and forget the session row.
     */
    private function dropCredentials(Request $request): void
    {
        foreach ((array) config('sanctum.guard', []) as $name) {
            $guard = $this->auth->guard($name);
            if ($guard instanceof SessionGuard && $guard->check()) {
                $guard->logoutCurrentDevice();
            }
        }

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        $this->auth->forgetGuards();
        $this->sessions->forget($request);
    }

    private function reject(Request $request, AuthSession $session): Response
    {
        if (! $session->isRevoked()) {
            $this->sessions->revoke($session, 'expired');
            $this->audit->log(AuditLogger::SESSION_EXPIRED, null, $session->id, [], $request);
        }

        $this->dropCredentials($request);

        return response()->json([
            'message' => __('auth.unauthorized'),
            'session_expired' => true,
        ], 401);
    }
}
