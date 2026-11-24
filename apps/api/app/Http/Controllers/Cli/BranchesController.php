<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cli;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Studio\BranchesController as StudioBranches;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Database branches for the CLI (`supabase-laravel branches ...`), under
 * /api/cli/v1/branches: the Studio routes never answer a token, these answer
 * nothing else, and only a token of an administrator that holds the scope
 * `branches`.
 *
 * The work is the one of the Studio controller. A token cannot authenticate
 * again as a session does (auth.reauth), so the equivalent is asked in the
 * request itself: a merge needs the name of the branch and the fingerprint
 * of the diff that was read (and BRANCHES_MERGE), a deletion needs the name
 * of the branch again (`confirm`).
 */
class BranchesController extends Controller
{
    public function __construct(private readonly StudioBranches $branches) {}

    public function index(): JsonResponse
    {
        return $this->branches->index();
    }

    public function store(Request $request): JsonResponse
    {
        return $this->branches->store($request);
    }

    public function diff(string $name): JsonResponse
    {
        return $this->branches->diff($name);
    }

    public function merge(Request $request, string $name): JsonResponse
    {
        return $this->branches->merge($request, $name);
    }

    public function destroy(Request $request, string $name): JsonResponse
    {
        if ($request->input('confirm') !== $name) {
            return new JsonResponse(['message' => __('studio.branch_confirm'), 'code' => 'confirmation_required'], 422);
        }

        return $this->branches->destroy($request, $name);
    }
}
