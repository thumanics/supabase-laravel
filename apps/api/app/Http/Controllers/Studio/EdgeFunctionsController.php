<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\DeployEdgeFunctionRequest;
use App\Http\Requests\Studio\InvokeEdgeFunctionRequest;
use App\Http\Requests\Studio\UpdateEdgeFunctionRequest;
use App\Models\EdgeFunction;
use App\Services\EdgeFunctions\EdgeFunctionDeployer;
use App\Services\EdgeFunctions\EdgeFunctionRelay;
use App\Services\EdgeFunctions\EdgeFunctionStorageException;
use App\Services\EdgeFunctions\EdgeFunctionStore;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Studio > Edge Functions (administrators). Not Studio > Functions, which
 * lists the SQL functions of the database.
 *
 * - GET    /api/studio/edge-functions                 functions and what the installation allows
 * - GET    /api/studio/edge-functions/{slug}          one function with its source files
 * - POST   /api/studio/edge-functions                 deploy (create, or the next version)
 * - PATCH  /api/studio/edge-functions/{slug}          verify_jwt, status, name
 * - DELETE /api/studio/edge-functions/{slug}          delete (code included)
 * - POST   /api/studio/edge-functions/{slug}/invoke   test call, answer shown
 *
 * The writes and the test call need a recent authentication (auth.reauth)
 * and no access token ever reaches them (AccessTokenScopes::neverWithToken):
 * deploying is running code. Each one is written to the activity log.
 */
class EdgeFunctionsController extends Controller
{
    public function __construct(
        private readonly EdgeFunctionDeployer $deployer,
        private readonly EdgeFunctionStore $store,
        private readonly EdgeFunctionRelay $relay,
    ) {}

    public function index(): JsonResponse
    {
        return new JsonResponse([
            'data' => EdgeFunction::query()->orderBy('slug')->get()->map(static fn (EdgeFunction $function): array => EdgeFunctionDeployer::present($function))->all(),
            'meta' => [
                'enabled' => $this->relay->enabled(),
                'relay_secret' => (string) config('functions.relay_secret', '') !== '',
                'max_files' => (int) config('functions.max_files', 50),
                'max_bytes' => (int) config('functions.max_bytes', 2 * 1024 * 1024),
                'extensions' => array_values((array) config('functions.extensions', [])),
                'reserved' => EdgeFunction::RESERVED,
                'statuses' => EdgeFunction::STATUSES,
            ],
        ]);
    }

    public function show(string $slug): JsonResponse
    {
        $function = $this->find($slug);
        $files = $this->store->read($function->slug, $function->files);

        return new JsonResponse(['data' => EdgeFunctionDeployer::present($function) + [
            'sources' => $files,
            'sources_missing' => count($files) < count($function->files ?? []),
        ]]);
    }

    public function store(DeployEdgeFunctionRequest $request): JsonResponse
    {
        try {
            $result = $this->deployer->deploy($request->slug(), $request->files(), $request->settings(), $request, 'studio');
        } catch (EdgeFunctionStorageException $exception) {
            return self::storageFailure($exception);
        }

        return new JsonResponse(['data' => EdgeFunctionDeployer::present($result['function'])], $result['created'] ? 201 : 200);
    }

    public function update(UpdateEdgeFunctionRequest $request, string $slug): JsonResponse
    {
        $function = $this->deployer->update($this->find($slug), $request->settings(), $request);

        return new JsonResponse(['data' => EdgeFunctionDeployer::present($function)]);
    }

    public function destroy(Request $request, string $slug): Response|JsonResponse
    {
        try {
            $this->deployer->delete($this->find($slug), $request, 'studio');
        } catch (EdgeFunctionStorageException $exception) {
            return self::storageFailure($exception);
        }

        return response()->noContent();
    }

    public function invoke(InvokeEdgeFunctionRequest $request, string $slug): JsonResponse
    {
        $function = $this->find($slug);

        if (! $this->relay->enabled()) {
            return new JsonResponse(['message' => __('edge_functions.disabled'), 'code' => 'functions_disabled'], 409);
        }

        $method = $request->invocationMethod();
        $body = $request->input('body');
        $result = $this->relay->invoke($function, $method, (string) $request->input('path', ''), $request->invocationHeaders(), is_string($body) ? $body : null);

        $this->deployer->record($request, 'edge_function.invoked', $function, [
            'method' => $method,
            'result' => $result['error'] ?? $result['status'],
        ]);

        if (isset($result['error'])) {
            $key = match ($result['error']) {
                'functions_timeout' => 'timeout',
                'functions_relay_secret_required' => 'relay_secret_required',
                'invalid_path' => 'invalid_path',
                default => 'unreachable',
            };

            return new JsonResponse(['message' => __('edge_functions.'.$key), 'code' => $result['error']], $result['status']);
        }

        return new JsonResponse(['data' => $result]);
    }

    /**
     * 503: the deployment did not happen, the API says why (never a path of the server).
     */
    public static function storageFailure(EdgeFunctionStorageException $exception): JsonResponse
    {
        report($exception);

        return new JsonResponse(['message' => __('edge_functions.storage', ['reason' => $exception->getMessage()]), 'code' => 'functions_storage_failed'], 503);
    }

    private function find(string $slug): EdgeFunction
    {
        return EdgeFunction::query()->where('slug', $slug)->firstOrFail();
    }
}
