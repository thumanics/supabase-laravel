<?php

declare(strict_types=1);

namespace App\Http\Controllers\Cli;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Studio\EdgeFunctionsController as StudioEdgeFunctions;
use App\Http\Requests\Studio\DeployEdgeFunctionRequest;
use App\Models\EdgeFunction;
use App\Services\EdgeFunctions\EdgeFunctionDeployer;
use App\Services\EdgeFunctions\EdgeFunctionStorageException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Edge functions for the CLI (`supabase-laravel functions list | deploy |
 * delete`), under /api/cli/v1/functions: a personal access token of an
 * administrator that holds the scope `functions`. The work is the one of
 * the Studio; a token cannot authenticate again (auth.reauth), so a
 * deletion names the function again (`confirm`).
 *
 * - GET    /api/cli/v1/functions          the functions
 * - POST   /api/cli/v1/functions          deploy {slug, name?, verify_jwt?, entrypoint?, files}
 * - DELETE /api/cli/v1/functions/{slug}   delete {confirm: slug}
 */
class FunctionsController extends Controller
{
    public function __construct(private readonly EdgeFunctionDeployer $deployer) {}

    public function index(): JsonResponse
    {
        return new JsonResponse([
            'data' => EdgeFunction::query()->orderBy('slug')->get()->map(static fn (EdgeFunction $function): array => EdgeFunctionDeployer::present($function))->all(),
        ]);
    }

    public function store(DeployEdgeFunctionRequest $request): JsonResponse
    {
        try {
            $result = $this->deployer->deploy($request->slug(), $request->files(), $request->settings(), $request, 'cli');
        } catch (EdgeFunctionStorageException $exception) {
            return StudioEdgeFunctions::storageFailure($exception);
        }

        return new JsonResponse(['data' => EdgeFunctionDeployer::present($result['function']) + ['created' => $result['created']]], $result['created'] ? 201 : 200);
    }

    public function destroy(Request $request, string $slug): JsonResponse
    {
        $function = EdgeFunction::query()->where('slug', $slug)->firstOrFail();

        if ($request->input('confirm') !== $slug) {
            return new JsonResponse(['message' => __('edge_functions.confirm'), 'code' => 'confirmation_required'], 422);
        }

        try {
            $this->deployer->delete($function, $request, 'cli');
        } catch (EdgeFunctionStorageException $exception) {
            return StudioEdgeFunctions::storageFailure($exception);
        }

        return new JsonResponse(['data' => ['deleted' => $slug]]);
    }
}
