<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Platform\Provisioning\ProjectCommand;
use App\Platform\Provisioning\ProjectLifecycle;
use App\Platform\Provisioning\ProvisioningException;

/**
 * Deferred deletion: the project stops being served at once (status
 * `deleting`), its data stays until `purge_after`, then projects:purge
 * removes the database, the role and the files.
 */
class ProjectsDelete extends ProjectCommand
{
    protected $signature = 'projects:delete {ref} {--days= : Days before the purge (default: projects.provisioning.purge_after_days)}';

    protected $description = 'Delete a project (data kept until the purge)';

    public function handle(ProjectLifecycle $lifecycle): int
    {
        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        $project = $this->findProject((string) $this->argument('ref'));

        if ($project === null) {
            return self::FAILURE;
        }

        $days = $this->option('days');

        if ($days !== null && ! ctype_digit((string) $days)) {
            $this->error('--days must be a whole number.');

            return self::FAILURE;
        }

        try {
            $lifecycle->delete($project, $days === null ? null : (int) $days, 'console');
        } catch (ProvisioningException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("Project {$project->ref} deleted: purge after ".$project->purge_after?->toIso8601String().'.');

        return self::SUCCESS;
    }
}
