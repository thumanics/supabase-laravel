<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\PlatformProject;
use App\Platform\Provisioning\ProjectCommand;
use App\Platform\Provisioning\ProjectProvisioner;
use App\Platform\Provisioning\ProvisioningException;
use App\Projects\Project;

/**
 * Runs the migrations project by project, one after the other, then gives
 * its reference data (roles, permissions, sidebar… the `seed` step) to a
 * project that has none: one created before that step existed. A project
 * that already has its roles is not seeded again. A project
 * that fails does not stop the others: it is reported (operation `failed`,
 * exit code 1) and its status is left as it was.
 */
class ProjectsMigrate extends ProjectCommand
{
    protected $signature = 'projects:migrate {ref? : Reference of one project} {--all : Every active or suspended project}';

    protected $description = 'Run the migrations of one project, or of all of them in turn';

    public function handle(ProjectProvisioner $provisioner): int
    {
        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        $ref = $this->argument('ref');

        if (is_string($ref) && $ref !== '') {
            $project = $this->findProject($ref);

            if ($project === null) {
                return self::FAILURE;
            }

            $projects = [$project];
        } elseif ($this->option('all')) {
            $projects = PlatformProject::query()
                ->whereIn('status', [Project::STATUS_ACTIVE, Project::STATUS_SUSPENDED])
                ->orderBy('id')
                ->get()
                ->all();
        } else {
            $this->error('Give a reference, or --all.');

            return self::FAILURE;
        }

        $failed = [];

        foreach ($projects as $project) {
            try {
                $code = $this->report($provisioner->run($provisioner->requestMigration($project, 'console')), $project->ref);
            } catch (ProvisioningException $e) {
                $this->error("Project {$project->ref}: ".$e->getMessage());
                $code = self::FAILURE;
            }

            if ($code !== self::SUCCESS) {
                $failed[] = $project->ref;
            }
        }

        if ($failed !== []) {
            $this->error(count($failed).' of '.count($projects).' project(s) failed: '.implode(', ', $failed));

            return self::FAILURE;
        }

        $this->info(count($projects).' project(s) migrated.');

        return self::SUCCESS;
    }
}
