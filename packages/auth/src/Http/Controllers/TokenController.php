<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Validated;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\JsonResponse;
use SupabaseLaravel\Auth\Events\PasswordVerificationAttempt;
use SupabaseLaravel\Auth\Exceptions\InvalidRefreshToken;
use SupabaseLaravel\Auth\Http\Requests\TokenRequest;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Services\MfaService;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Services\TokenService;
use SupabaseLaravel\Auth\Settings\AuthSettings;
use SupabaseLaravel\Auth\Support\AccountBan;
use SupabaseLaravel\Auth\Support\Users;

/**
 * POST /auth/v1/token?grant_type=password|refresh_token — the entry point of
 * non-browser clients (mobile, scripts). Browsers keep the session cookie.
 */
class TokenController extends Controller
{
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly TokenService $tokens,
        private readonly MfaService $mfa,
    ) {}

    public function __invoke(TokenRequest $request): JsonResponse
    {
        return $request->grantType() === 'refresh_token'
            ? $this->refresh($request)
            : $this->password($request);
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
