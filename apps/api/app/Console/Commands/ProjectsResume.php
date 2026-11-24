<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Platform\Provisioning\ProjectCommand;
use App\Platform\Provisioning\ProjectLifecycle;
use App\Platform\Provisioning\ProvisioningException;

class ProjectsResume extends ProjectCommand
{
    protected $signature = 'projects:resume {ref}';

    protected $description = 'Resume a suspended project';

    public function handle(ProjectLifecycle $lifecycle): int
    {
        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        $project = $this->findProject((string) $this->argument('ref'));

        if ($project === null) {
            return self::FAILURE;
        }

        try {
            $lifecycle->resume($project, 'console');
        } catch (ProvisioningException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Project {$project->ref} resumed.");

        return self::SUCCESS;
    }
}
