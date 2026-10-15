<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Http\Requests\LogoutRequest;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Services\SessionManager;

/**
 * Devices of the authenticated user: list, revoke one, logout with a scope.
 */
class SessionController extends Controller
{
    public function __construct(
        private readonly AuthFactory $auth,
        private readonly SessionManager $sessions,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $current = $this->sessions->current($request);

        return response()->json([
            'sessions' => $this->sessions->activeFor($request->user())
                ->map(fn (AuthSession $session) => $session->toDevice($current?->id))
                ->values(),
        ]);
    }

    public function destroy(Request $request, string $id): JsonResponse
    {
        $session = AuthSession::query()
            ->whereKey($id)
            ->where('user_id', $request->user()->getAuthIdentifier())
            ->first();

        if ($session === null) {
            return $this->error(__('query.no_results'), 'not_found', 404);
        }

        $current = $this->sessions->current($request);

        if ($current !== null && $session->id === $current->id) {
            return $this->logoutCurrent($request, 'local');
        }

        // Killing another device from a session that has not proven its
        // second factor is refused: a stolen password must not reach them.
        if ($request->attributes->get('auth.mfa_required') === true
            && $request->attributes->get(SessionManager::ATTRIBUTE_AAL) !== AuthSession::AAL2) {
            return response()->json(['message' => __('auth.otp_required'), 'otp_required' => true], 403);
        }

        $this->sessions->revoke($session, 'revoked_by_user');

        return response()->json(['message' => 'Session revoked.', 'id' => $session->id]);
    }

    public function logout(LogoutRequest $request): JsonResponse
    {
        $user = $request->user();
        $current = $this->sessions->current($request);
        $scope = $request->scope();

        if ($scope === 'others') {
            $count = $this->sessions->revokeAll($user, $current?->id, 'logout_others');

            return response()->json(['message' => 'Other sessions revoked.', 'revoked' => $count]);
        }

        if ($scope === 'global') {
            $this->sessions->revokeAll($user, $current?->id, 'logout_global');
        }

        return $this->logoutCurrent($request, $scope);
    }

    private function logoutCurrent(Request $request, string $scope): JsonResponse
    {
        foreach ((array) config('sanctum.guard', []) as $name) {
            $guard = $this->auth->guard($name);
            if ($guard instanceof SessionGuard && $guard->check()) {
                // Fires Logout: the row is revoked by EndSessionOnLogout.
                $guard->logoutCurrentDevice();
            }
        }

        $this->sessions->end($request, $scope === 'global' ? 'logout_global' : 'logout');

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(['message' => __('auth.logout_success'), 'scope' => $scope]);
    }
}
