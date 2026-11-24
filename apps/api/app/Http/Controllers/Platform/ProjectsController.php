<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Jobs\Platform\RunProjectOperation;
use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectOperation;
use App\Models\Platform\ProjectUsageDaily;
use App\Platform\PlatformLimits;
use App\Platform\Provisioning\ProjectLifecycle;
use App\Platform\Provisioning\ProjectNames;
use App\Platform\Provisioning\ProjectProvisioner;
use App\Platform\Provisioning\ProvisioningException;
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

    /**
     * Asynchronous creation: the project is registered (provisioning) and an
     * operation is queued; the answer carries the id of the operation.
     */
    public function store(Request $request, ProjectProvisioner $provisioner): JsonResponse
    {
        $input = $this->validated($request, [
            'ref' => ['sometimes', 'nullable', 'string', 'regex:/^[a-z0-9]{20}$/'],
            'name' => ['required', 'string', 'max:100'],
            'host' => ['sometimes', 'nullable', 'string', 'max:253'],
        ]);

        if ($input instanceof JsonResponse) {
            return $input;
        }

        $ref = (string) ($input['ref'] ?? '') ?: ProjectNames::randomRef();

        // Without a host, the project is named under the base domain of the installation.
        if (! is_string($input['host'] ?? null) || $input['host'] === '') {
            $domain = app(PlatformLimits::class)->setting(PlatformLimits::BASE_DOMAIN);

            if (! is_string($domain) || $domain === '') {
                return $this->error(422, 'validation_failed', 'The host is required (no base domain is set).');
            }

            $input['host'] = $ref.'.'.$domain;
        }

        try {
            $operation = $provisioner->request($ref, (string) $input['name'], (string) $input['host'], [], $this->requester($request));
        } catch (ProvisioningException $e) {
            return $this->refused($e);
        }

        return $this->queued($operation, $ref);
    }

    /**
     * Deferred deletion: served no more from now on, purged after the retention.
     */
    public function destroy(Request $request, string $ref, ProjectLifecycle $lifecycle): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        try {
            $lifecycle->delete($project, null, $this->requester($request));
        } catch (ProvisioningException $e) {
            return $this->refused($e);
        }

        return response()->json(['data' => $this->present($project->loadMissing('domains'))], 202);
    }

    public function migrate(Request $request, string $ref, ProjectProvisioner $provisioner): JsonResponse
    {
        $project = $this->project($ref);

        if ($project === null) {
            return $this->projectNotFound();
        }

        try {
            $operation = $provisioner->requestMigration($project, $this->requester($request));
        } catch (ProvisioningException $e) {
            return $this->refused($e);
        }

        return $this->queued($operation, $project->ref);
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

    private function queued(ProjectOperation $operation, string $ref): JsonResponse
    {
        $queue = config('projects.provisioning.queue');

        RunProjectOperation::dispatch($operation->id)->onQueue(is_string($queue) && $queue !== '' ? $queue : null);

        return response()->json(['data' => $this->presentOperation($operation->refresh(), $ref)], 202);
    }

    private function refused(ProvisioningException $e): JsonResponse
    {
        $conflict = ['ref_taken', 'host_taken', 'database_exists', 'role_exists', 'target_forbidden', 'invalid_transition', 'project_protected', 'operation_in_progress', 'cluster_open', 'admin_role_forbidden'];

        return $this->error(in_array($e->reason, $conflict, true) ? 409 : 422, $e->reason, $e->getMessage());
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
            'purge_after' => $project->purge_after?->toIso8601String(),
            'last_migration' => $project->last_migration,
            'limits' => app(PlatformLimits::class)->effective($project),
            'over_limits' => (array) (ProjectUsageDaily::query()->where('project_id', $project->id)->orderByDesc('day')->first()?->over_limits),
            'created_at' => $project->created_at?->toIso8601String(),
            'updated_at' => $project->updated_at?->toIso8601String(),
        ];
    }
}
