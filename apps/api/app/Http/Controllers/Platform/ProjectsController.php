<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Models\Platform\PlatformProject;
use App\Projects\Project;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProjectsController extends PlatformController
{
    public function index(): JsonResponse
    {
        $projects = PlatformProject::query()->with('domains')->orderBy('id')->get();

        return response()->json(['data' => $projects->map(fn (PlatformProject $p): array => $this->present($p))->all()]);
    }

    public function show(string $ref): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        return response()->json(['data' => $this->present($project->loadMissing('domains'))]);
    }

    public function suspend(Request $request, string $ref): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        $input = $this->validated($request, ['reason' => ['required', 'string', 'max:500']]);

        if ($input instanceof JsonResponse) {
            return $input;
        }

        if ($project->status !== Project::STATUS_ACTIVE) {
            return $this->error(409, 'invalid_transition', 'Only an active project can be suspended.');
        }

        $project->forceFill([
            'status' => Project::STATUS_SUSPENDED,
            'suspended_at' => now(),
            'suspension_reason' => (string) $input['reason'],
        ])->save();

        $this->applied($request, $project, 'suspend');

        return response()->json(['data' => $this->present($project->loadMissing('domains'))]);
    }

    public function resume(Request $request, string $ref): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        if ($project->status !== Project::STATUS_SUSPENDED) {
            return $this->error(409, 'invalid_transition', 'Only a suspended project can be resumed.');
        }

        $project->forceFill([
            'status' => Project::STATUS_ACTIVE,
            'suspended_at' => null,
            'suspension_reason' => null,
        ])->save();

        $this->applied($request, $project, 'resume');

        return response()->json(['data' => $this->present($project->loadMissing('domains'))]);
    }

    /**
     * No database coordinates, no secret.
     *
     * @return array<string, mixed>
     */
    private function present(PlatformProject $project): array
    {
        return [
            'ref' => $project->ref,
            'name' => $project->name,
            'status' => $project->status,
            'domains' => $project->domains->map(fn ($d): array => [
                'host' => $d->host,
                'kind' => $d->kind,
                'is_primary' => (bool) $d->is_primary,
            ])->values()->all(),
            'suspended_at' => $project->suspended_at?->toIso8601String(),
            'suspension_reason' => $project->suspension_reason,
            'created_at' => $project->created_at?->toIso8601String(),
            'updated_at' => $project->updated_at?->toIso8601String(),
        ];
    }
}
