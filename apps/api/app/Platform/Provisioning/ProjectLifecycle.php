<?php

declare(strict_types=1);

namespace App\Platform\Provisioning;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectOperation;
use App\Projects\Project;
use App\Projects\ProjectRegistry;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Support\Carbon;

/**
 * The immediate status changes of a project: suspend, resume, deferred
 * deletion. Each writes a `project_operations` row (done) and forgets the
 * cached host -> project resolutions, so it is served from the next request.
 */
class ProjectLifecycle
{
    public function __construct(
        private readonly ProjectRegistry $registry,
        private readonly ProjectProvisioner $provisioner,
        private readonly Config $config,
    ) {}

    public function suspend(PlatformProject $project, string $reason, ?string $requestedBy = null): void
    {
        if ($project->status !== Project::STATUS_ACTIVE) {
            throw new ProvisioningException('invalid_transition', 'Only an active project can be suspended.');
        }

        $project->forceFill([
            'status' => Project::STATUS_SUSPENDED,
            'suspended_at' => Carbon::now(),
            'suspension_reason' => mb_substr($reason, 0, 500),
        ])->save();

        $this->applied($project, 'suspend', $requestedBy);
    }

    public function resume(PlatformProject $project, ?string $requestedBy = null): void
    {
        if ($project->status !== Project::STATUS_SUSPENDED) {
            throw new ProvisioningException('invalid_transition', 'Only a suspended project can be resumed.');
        }

        $project->forceFill(['status' => Project::STATUS_ACTIVE, 'suspended_at' => null, 'suspension_reason' => null])->save();

        $this->applied($project, 'resume', $requestedBy);
    }

    /**
     * Deferred deletion: the project stops being served now, its database,
     * role and files stay until `purge_after` (projects:purge).
     */
    public function delete(PlatformProject $project, ?int $days = null, ?string $requestedBy = null): void
    {
        try {
            PlatformProject::query()->getConnection()->transaction(function () use ($project, $days, $requestedBy): void {
                // What is decided is the row as it is now, locked: a creation
                // that ends meanwhile waits, then finds the project deleted.
                $locked = PlatformProject::query()->whereKey($project->getKey())->lockForUpdate()->first();

                if ($locked === null || in_array($locked->status, [Project::STATUS_DELETING, Project::STATUS_DELETED], true)) {
                    throw new ProvisioningException('invalid_transition', 'The project is already deleted.');
                }

                if (! $this->provisioner->ownsTarget($locked)) {
                    throw new ProvisioningException('project_protected', 'This project was not provisioned here (the installation itself): it cannot be deleted.');
                }

                if (ProjectOperation::query()->where('project_id', $locked->id)->whereIn('status', ['pending', 'running'])->exists()) {
                    throw new ProvisioningException('operation_in_progress', 'An operation is waiting or running on this project.');
                }

                $days = max(0, $days ?? (int) $this->config->get('projects.provisioning.purge_after_days', 30));

                $locked->forceFill(['status' => Project::STATUS_DELETING, 'purge_after' => Carbon::now()->addDays($days)])->save();

                $this->record($locked, 'delete', $requestedBy);
            });
        } finally {
            $project->refresh();
        }

        $this->forget($project);
    }

    private function applied(PlatformProject $project, string $type, ?string $requestedBy): void
    {
        $this->record($project, $type, $requestedBy);
        $this->forget($project);
    }

    private function record(PlatformProject $project, string $type, ?string $requestedBy): void
    {
        ProjectOperation::query()->create([
            'project_id' => $project->id,
            'type' => $type,
            'status' => 'done',
            'requested_by' => $requestedBy,
            'started_at' => Carbon::now(),
            'finished_at' => Carbon::now(),
        ]);
    }

    private function forget(PlatformProject $project): void
    {
        $project->unsetRelation('domains')->unsetRelation('origins');
        $this->registry->forget($this->registry->toProject($project));
    }
}
