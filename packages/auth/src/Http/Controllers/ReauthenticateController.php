<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use SupabaseLaravel\Auth\Exceptions\MfaException;
use SupabaseLaravel\Auth\Http\Requests\ReauthenticateRequest;
use SupabaseLaravel\Auth\Models\MfaFactor;
use SupabaseLaravel\Auth\Services\MfaService;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Support\Users;

/**
 * POST /auth/v1/reauthenticate — prove the password (or a factor code)
 * again before a sensitive action guarded by `auth.reauth`.
 */
class ReauthenticateController extends Controller
{
    public function __construct(
        private readonly SessionManager $sessions,
        private readonly MfaService $mfa,
    ) {}

    public function __invoke(ReauthenticateRequest $request): JsonResponse
    {
        $user = $request->user();
        $session = $this->sessions->current($request);

        if ($session === null) {
            return $this->error(__('auth.unauthorized'), 'no_session', 401);
        }

        if ($request->filled('password')) {
            if (! Users::provider()->validateCredentials($user, ['password' => (string) $request->input('password')])) {
                return $this->error(__('auth.login_failed'), 'invalid_credentials', 401);
            }

            $this->sessions->reauthenticate($session, 'password');
        } else {
            $factor = MfaFactor::query()
                ->whereKey($request->input('factor_id'))
                ->where('user_id', $user->getAuthIdentifier())
                ->where('status', MfaFactor::STATUS_VERIFIED)
                ->first();

            if ($factor === null) {
                return $this->error(__('query.no_results'), 'not_found', 404);
            }

            try {
                $challenge = $this->mfa->challenge($factor, $request);
                $this->mfa->verify($factor, $challenge, (string) $request->input('code'), $request);
            } catch (MfaException $e) {
                return $this->error($e->getMessage(), $e->reason, $e->status);
            }

            $this->sessions->reauthenticate($session->refresh(), $factor->type);
        }

        return response()->json([
            'message' => 'Reauthenticated.',
            'reauthenticated_at' => $session->reauthenticated_at?->toIso8601String(),
            'window_minutes' => (int) config('supabase-auth.reauth.window_minutes', 5),
        ]);
    }
}
