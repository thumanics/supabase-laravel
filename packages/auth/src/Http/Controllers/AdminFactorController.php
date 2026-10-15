<?php

namespace SupabaseLaravel\Auth\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Auth\Services\MfaService;
use SupabaseLaravel\Auth\Support\Users;

/**
 * DELETE /auth/v1/admin/users/{user}/factors — an administrator resets the
 * second factors of an account that lost its device.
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
}
