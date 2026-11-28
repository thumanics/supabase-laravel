<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Validated;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\JsonResponse;
use SupabaseLaravel\Auth\Events\PasswordVerificationAttempt;
use SupabaseLaravel\Auth\Exceptions\InvalidRefreshToken;
use SupabaseLaravel\Auth\Exceptions\PkceException;
use SupabaseLaravel\Auth\Http\Requests\TokenRequest;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Services\MfaService;
use SupabaseLaravel\Auth\Services\PkceService;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Services\TokenService;
use SupabaseLaravel\Auth\Settings\AuthSettings;
use SupabaseLaravel\Auth\Support\AccountBan;
use SupabaseLaravel\Auth\Support\Users;

/**
 * POST /auth/v1/token?grant_type=password|refresh_token|pkce — the entry point
 * of non-browser clients (mobile, scripts). Browsers keep the session cookie.
 * `pkce` trades the code of a PKCE flow and its verifier for the session
 * (supabase-js `exchangeCodeForSession`), with the answers of GoTrue.
 */
class TokenController extends Controller
{
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly TokenService $tokens,
        private readonly MfaService $mfa,
        private readonly PkceService $pkce,
    ) {}

    public function __invoke(TokenRequest $request): JsonResponse
    {
        return match ($request->grantType()) {
            'refresh_token' => $this->refresh($request),
            'pkce' => $this->exchange($request),
            default => $this->password($request),
        };
    }

    private function password(TokenRequest $request): JsonResponse
    {
        $credentials = $request->only(['email', 'password']);
        $guardName = (string) ((array) config('sanctum.guard', ['web']))[0];
        $provider = Users::provider();

        $user = $provider->retrieveByCredentials($credentials);
        $valid = $user !== null && $provider->validateCredentials($user, $credentials);

        $attempt = new PasswordVerificationAttempt($user, $valid);
        event($attempt);

        if (! $valid || $attempt->rejected()) {
            event(new Failed($guardName, $user, $credentials));

            return $this->error(__('auth.login_failed'), 'invalid_grant', 400);
        }

        /** @var Authenticatable $user */
        event(new Validated($guardName, $user));

        if (! empty($user->is_blocked)) {
            return $this->error(__('auth.login_failed'), 'user_blocked', 403);
        }

        if (AccountBan::isBanned($user)) {
            return $this->banned($user);
        }

        if ($user instanceof MustVerifyEmail && ! $user->hasVerifiedEmail()) {
            return $this->error(__('auth.email_verify_failed'), 'email_not_verified', 403);
        }

        $session = $this->sessions->start($request, $user, [
            'kind' => AuthSession::KIND_TOKEN,
            'device_name' => $request->input('device_name'),
            'method' => 'password',
        ]);

        $tokens = $this->tokens->issue($session, $user);

        return response()->json($tokens + [
            'aal' => $session->aal,
            'mfa_required' => $this->mfaRequired($user),
            'user' => $this->userPayload($user),
        ]);
    }

    /**
     * GoTrue PKCEGrant: 400 `validation_failed` without a code or a
     * verifier, 404 `flow_state_not_found`, 422 `flow_state_expired`, 400
     * `bad_code_verifier`. The code is spent by the exchange that succeeds.
     * The account is checked again (blocked, banned) like every other way
     * this API opens a session.
     */
    private function exchange(TokenRequest $request): JsonResponse
    {
        $authCode = (string) $request->input('auth_code');
        $verifier = (string) $request->input('code_verifier');

        if ($authCode === '' || $verifier === '') {
            return $this->error('invalid request: both auth code and code verifier should be non-empty', 'validation_failed', 400, 'validation_failed');
        }

        try {
            $flow = $this->pkce->exchange($authCode, $verifier);
        } catch (PkceException $exception) {
            return $this->error($exception->getMessage(), $exception->errorCode, $exception->status, $exception->errorCode);
        }

        $user = Users::provider()->retrieveById($flow->user_id);

        if ($user === null) {
            return $this->error('invalid flow state, no valid flow state found', 'flow_state_not_found', 404, 'flow_state_not_found');
        }

        if (! empty($user->is_blocked)) {
            return $this->error(__('auth.login_failed'), 'user_blocked', 403);
        }

        if (AccountBan::isBanned($user)) {
            return $this->banned($user);
        }

        $session = $this->sessions->start($request, $user, [
            'kind' => AuthSession::KIND_TOKEN,
            'method' => PkceService::sessionMethod($flow),
        ]);

        return response()->json($this->tokens->issue($session, $user) + [
            'aal' => $session->aal,
            'mfa_required' => $this->mfaRequired($user),
            'user' => $this->userPayload($user),
        ]);
    }

    private function refresh(TokenRequest $request): JsonResponse
    {
        try {
            $tokens = $this->tokens->refresh((string) $request->input('refresh_token'));
        } catch (InvalidRefreshToken $e) {
            if ($e->reason === 'banned') {
                return response()->json(['message' => $e->getMessage(), 'code' => AccountBan::CODE, 'banned_until' => $e->bannedUntil], 403);
            }

            // `code` stays `invalid_grant`; the GoTrue code says which case it is.
            return $this->error($e->getMessage(), 'invalid_grant', $e->reason === 'reused' ? 401 : 400, match ($e->reason) {
                'reused' => 'refresh_token_already_used',
                'expired', 'session_ended' => 'session_expired',
                default => 'refresh_token_not_found',
            });
        }

        return response()->json($tokens);
    }

    private function mfaRequired(Authenticatable $user): bool
    {
        if (method_exists($user, 'getOtpEnabledAttribute') && $user->getOtpEnabledAttribute()) {
            return true;
        }

        if (app(AuthSettings::class)->mfaRequiredFor($user)) {
            return true;
        }

        return $this->mfa->hasVerifiedFactor($user);
    }
}
