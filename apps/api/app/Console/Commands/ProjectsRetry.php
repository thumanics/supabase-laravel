<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectOperation;
use App\Platform\Provisioning\ProjectCommand;
use App\Platform\Provisioning\ProjectProvisioner;
use App\Platform\Provisioning\ProvisioningException;

/**
 * Runs again an operation (provision, migrate, purge) that failed or never
 * started: it continues after the last step done.
 */
class ProjectsRetry extends ProjectCommand
{
    protected $signature = 'projects:retry {operation : Id of the operation} {--force : Also take an operation left running by a process that died}';

    protected $description = 'Resume a failed operation on a project';

    public function handle(ProjectProvisioner $provisioner): int
    {
        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        $id = (string) $this->argument('operation');
        $operation = ctype_digit($id) ? ProjectOperation::query()->find((int) $id) : null;

        if ($operation === null) {
            $this->error('No such operation.');

            return self::FAILURE;
        }

        try {
            $operation = $provisioner->run($operation, (bool) $this->option('force'));
        } catch (ProvisioningException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        return $this->report($operation, (string) PlatformProject::query()->whereKey($operation->project_id)->value('ref'));
    }
}
