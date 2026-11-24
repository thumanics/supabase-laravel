<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Http\Middleware\AuthenticatePlatform;
use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectOperation;
use App\Projects\Project;
use App\Projects\ProjectRegistry;
use App\Projects\ProjectUserGuard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * Shared helpers of the platform management API: error shape
 * `{error, message}`, project lookup, operation journal, cache invalidation.
 */
abstract class PlatformController extends Controller
{
    public function __construct(protected readonly ProjectRegistry $registry) {}

    protected function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['error' => $code, 'message' => $message], $status);
    }

    protected function project(string $ref): ?PlatformProject
    {
        if (! Project::isValidRef($ref)) {
            return null;
        }

        return PlatformProject::query()->where('ref', $ref)->first();
    }

    protected function projectNotFound(): JsonResponse
    {
        return $this->error(404, 'project_not_found', 'No such project.');
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>|JsonResponse the validated input, or the 422 answer
     */
    protected function validated(Request $request, array $rules): array|JsonResponse
    {
        $validator = Validator::make($request->json()->all() ?: $request->all(), $rules);

        if ($validator->fails()) {
            return response()->json([
                'error' => 'validation_failed',
                'message' => (string) $validator->errors()->first(),
                'errors' => $validator->errors()->toArray(),
            ], 422);
        }

        return $validator->validated();
    }

    /**
     * The limit of accounts as the database of the project enforces it
     * (ProjectUserGuard). Best effort: a project that cannot be reached now
     * gets it with its next migration or usage collection.
     */
    protected function syncUserGuard(PlatformProject $project): void
    {
        if (! in_array($project->status, [Project::STATUS_ACTIVE, Project::STATUS_SUSPENDED], true)) {
            return;
        }

        try {
            $project->unsetRelation('domains')->unsetRelation('origins');
            app(ProjectUserGuard::class)->sync($this->registry->toProject($project));
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Who asks, as written in `project_operations.requested_by`. */
    protected function requester(Request $request): ?string
    {
        return AuthenticatePlatform::actor($request);
    }

    /**
     * @return array<string, mixed>
     */
    protected function presentOperation(ProjectOperation $operation, ?string $ref = null): array
    {
        return [
            'id' => $operation->id,
            'project' => $ref ?? PlatformProject::query()->whereKey($operation->project_id)->value('ref'),
            'type' => $operation->type,
            'status' => $operation->status,
            'step' => $operation->step,
            'error' => $operation->error,
            'requested_by' => $operation->requested_by,
            'started_at' => $operation->started_at?->toIso8601String(),
            'finished_at' => $operation->finished_at?->toIso8601String(),
            'created_at' => $operation->created_at?->toIso8601String(),
        ];
    }

    /**
     * Journal of the change (type, done, who) and the end of the cached
     * host -> project resolutions of the project, so the change is served
     * from the next request on.
     *
     * @param  list<string>  $extraHosts  hosts that no longer belong to the project
     */
    protected function applied(Request $request, PlatformProject $project, string $type, array $extraHosts = []): void
    {
        ProjectOperation::query()->create([
            'project_id' => $project->id,
            'type' => $type,
            'status' => 'done',
            'requested_by' => $this->requester($request),
            'started_at' => now(),
            'finished_at' => now(),
        ]);

        $project->unsetRelation('domains')->unsetRelation('origins');
        $this->registry->forget($this->registry->toProject($project));

        foreach ($extraHosts as $host) {
            cache()->forget(ProjectRegistry::CACHE_PREFIX.strtolower($host));
        }
    }
}
