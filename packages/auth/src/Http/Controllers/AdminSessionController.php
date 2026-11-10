<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Auth\Events\SessionRevokedByAdmin;
use SupabaseLaravel\Auth\Models\AuthSession;
use SupabaseLaravel\Auth\Services\SessionManager;
use SupabaseLaravel\Auth\Support\Users;

/**
 * Device sessions of any account, for administrators:
 * GET /auth/v1/admin/users/{user}/sessions, DELETE .../sessions/{id},
 * DELETE .../sessions (every device). Same shape as the user's own
 * /auth/v1/sessions.
 */
class AdminSessionController extends Controller
{
    public function __construct(private readonly SessionManager $sessions) {}

    public function index(Request $request, string $user): JsonResponse
    {
        $target = Users::provider()->retrieveById($user);

        if ($target === null) {
            return $this->error(__('query.no_results'), 'not_found', 404);
        }

        return response()->json([
            'sessions' => $this->sessions->activeFor($target)
                ->map(fn (AuthSession $session) => $session->toDevice())
                ->values(),
        ]);
    }

    public function destroy(Request $request, string $user, string $id): JsonResponse
    {
        $target = Users::provider()->retrieveById($user);

        if ($target === null) {
            return $this->error(__('query.no_results'), 'not_found', 404);
        }

        $session = AuthSession::query()
            ->whereKey($id)
            ->where('user_id', $target->getAuthIdentifier())
            ->first();

        if ($session === null) {
            return $this->error(__('query.no_results'), 'not_found', 404);
        }

        DB::transaction(fn () => $this->sessions->revoke($session, 'revoked_by_admin'));
        $this->announce($target, 1, $request->user());

        return response()->json(['message' => 'Session revoked.', 'id' => $session->id]);
    }

    public function destroyAll(Request $request, string $user): JsonResponse
    {
        $target = Users::provider()->retrieveById($user);

        if ($target === null) {
            return $this->error(__('query.no_results'), 'not_found', 404);
        }

        $count = (int) DB::transaction(fn (): int => $this->sessions->revokeAll($target, null, 'revoked_by_admin'));
        $this->announce($target, $count, $request->user());

        return response()->json(['message' => 'Sessions revoked.', 'revoked' => $count]);
    }

    private function announce(Authenticatable $target, int $count, ?Authenticatable $by): void
    {
        if ($count > 0) {
            SessionRevokedByAdmin::dispatch($target, $count, $by);
        }
    }
}
