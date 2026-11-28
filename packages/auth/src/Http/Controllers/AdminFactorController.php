<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Models\MfaFactor;
use SupabaseLaravel\Auth\Services\MfaService;
use SupabaseLaravel\Auth\Support\Users;

/**
 * Second factors of any account, for administrators:
 *   DELETE /auth/v1/admin/users/{user}/factors — reset of an account that
 *   lost its device (every factor, recovery code and passkey);
 *   GET    /auth/v1/admin/users/{user}/factors — supabase-js
 *   `auth.admin.mfa.listFactors({ userId })`: the list itself, as GoTrue;
 *   DELETE /auth/v1/admin/users/{user}/factors/{factor} —
 *   `auth.admin.mfa.deleteFactor({ userId, id })`: the factor removed.
 */
class AdminFactorController extends Controller
{
    public function __construct(private readonly MfaService $mfa) {}

    public function reset(Request $request, string $user): JsonResponse
    {
        $target = Users::provider()->retrieveById($user);

        if ($target === null) {
            return $this->error(__('query.no_results'), 'not_found', 404);
        }

        $count = $this->mfa->resetFactors($target, $request->user());

        return response()->json(['message' => 'Factors reset.', 'factors_removed' => $count]);
    }

    public function index(string $user): JsonResponse
    {
        $target = Users::provider()->retrieveById($user);

        if ($target === null) {
            return $this->error(__('query.no_results'), 'user_not_found', 404, 'user_not_found');
        }

        return response()->json($this->mfa->factorsOf($target)->map(fn (MfaFactor $factor): array => $this->factor($factor))->values()->all());
    }

    public function destroy(Request $request, string $user, string $factor): JsonResponse
    {
        $target = Users::provider()->retrieveById($user);

        if ($target === null) {
            return $this->error(__('query.no_results'), 'user_not_found', 404, 'user_not_found');
        }

        $model = MfaFactor::query()->whereKey($factor)->where('user_id', $target->getAuthIdentifier())->first();

        if ($model === null) {
            return $this->error(__('query.no_results'), 'mfa_factor_not_found', 404, 'mfa_factor_not_found');
        }

        $public = $this->factor($model);
        $this->mfa->unenroll($model, $request->user());

        return response()->json($public);
    }

    /**
     * The GoTrue factor (`factor_type`) next to the keys of this project.
     *
     * @return array<string, mixed>
     */
    private function factor(MfaFactor $factor): array
    {
        $public = $factor->toPublic();

        return $public + [
            'factor_type' => $public['type'],
            'updated_at' => $factor->getAttribute('updated_at')?->format(DATE_ATOM),
        ];
    }
}
