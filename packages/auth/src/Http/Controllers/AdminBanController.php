<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Http\Requests\BanUserRequest;
use SupabaseLaravel\Auth\Services\BanService;
use SupabaseLaravel\Auth\Support\AccountBan;
use SupabaseLaravel\Auth\Support\Users;

/**
 * POST /auth/v1/admin/users/{user}/ban {duration} and POST .../unban —
 * Supabase auth.admin.updateUserById({ ban_duration }).
 */
class AdminBanController extends Controller
{
    public function __construct(private readonly BanService $bans) {}

    public function ban(BanUserRequest $request, string $user): JsonResponse
    {
        $target = Users::provider()->retrieveById($user);

        if ($target === null) {
            return $this->error(__('query.no_results'), 'not_found', 404);
        }

        if ($request->user()?->getAuthIdentifier() === $target->getAuthIdentifier()) {
            return $this->error('You cannot ban your own account.', 'self_ban', 422);
        }

        $until = $this->bans->ban($target, $request->minutes(), $request->user());

        return response()->json(['message' => 'User banned.', 'banned_until' => $until->toIso8601String()]);
    }

    public function unban(Request $request, string $user): JsonResponse
    {
        $target = Users::provider()->retrieveById($user);

        if ($target === null) {
            return $this->error(__('query.no_results'), 'not_found', 404);
        }

        if (AccountBan::bannedUntil($target) !== null) {
            $this->bans->unban($target, $request->user());
        }

        return response()->json(['message' => 'User unbanned.', 'banned_until' => null]);
    }
}
