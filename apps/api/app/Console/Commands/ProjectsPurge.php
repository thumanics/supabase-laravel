<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\PlatformProject;
use App\Platform\Provisioning\ProjectCommand;
use App\Platform\Provisioning\ProjectProvisioner;
use App\Platform\Provisioning\ProvisioningException;
use App\Projects\Project;

/**
 * Removes for good the deleted projects whose retention is over: database,
 * role, files, then status `deleted`. Run by projects:schedule-run once an
 * hour. A purge that failed is resumed by the next run.
 */
class ProjectsPurge extends ProjectCommand
{
    protected $signature = 'projects:purge';

    protected $description = 'Purge the deleted projects whose retention is over';

    public function handle(ProjectProvisioner $provisioner): int
    {
        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        $projects = PlatformProject::query()
            ->where('status', Project::STATUS_DELETING)
            ->whereNotNull('purge_after')
            ->where('purge_after', '<=', now())
            ->orderBy('id')
            ->get();

        $exit = self::SUCCESS;

        foreach ($projects as $project) {
            try {
                $code = $this->report($provisioner->run($provisioner->requestPurge($project, 'console')), $project->ref);
            } catch (ProvisioningException $e) {
                $this->error("Project {$project->ref}: ".$e->getMessage());
                $code = self::FAILURE;
            }

            $exit = $code === self::SUCCESS ? $exit : self::FAILURE;
        }

        if ($projects->isEmpty()) {
            $this->line('Nothing to purge.');
        }

        return $exit;
    }
}
