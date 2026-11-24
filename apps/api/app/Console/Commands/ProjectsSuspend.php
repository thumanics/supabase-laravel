<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Platform\Provisioning\ProjectCommand;
use App\Platform\Provisioning\ProjectLifecycle;
use App\Platform\Provisioning\ProvisioningException;

class ProjectsSuspend extends ProjectCommand
{
    protected $signature = 'projects:suspend {ref} {--reason= : Why (kept in the registry)}';

    protected $description = 'Suspend a project: its requests get 503, its jobs and schedule stop';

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
            $lifecycle->suspend($project, (string) ($this->option('reason') ?: 'Suspended from the console'), 'console');
        } catch (ProvisioningException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Project {$project->ref} suspended.");

        return self::SUCCESS;
    }
}
