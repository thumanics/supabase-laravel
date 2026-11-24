<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\PlatformProject;
use App\Platform\Backup\ProjectBackups;
use App\Platform\Provisioning\ProjectCommand;
use App\Platform\Provisioning\ProvisioningException;
use App\Projects\Project;

/**
 * Backs up one project, or every active or suspended one (`--all`): dump of
 * its database with its own credentials and files under its storage root, in
 * an encrypted archive under `projects/<ref>/backups`. A project that fails
 * is reported without stopping the others.
 */
class ProjectsBackup extends ProjectCommand
{
    protected $signature = 'projects:backup {ref? : Reference of the project} {--all : Every active or suspended project} {--only-db : Leave the files out}';

    protected $description = 'Back up the database and the files of a project into an encrypted archive';

    public function handle(ProjectBackups $backups): int
    {
        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        $ref = $this->argument('ref');

        if ((bool) $this->option('all') === is_string($ref)) {
            $this->error('Give the reference of a project, or --all.');

            return self::FAILURE;
        }

        if (is_string($ref)) {
            $project = $this->findProject($ref);
            $projects = $project === null ? [] : [$project];
        } else {
            $projects = PlatformProject::query()
                ->whereIn('status', [Project::STATUS_ACTIVE, Project::STATUS_SUSPENDED])
                ->orderBy('id')
                ->get()
                ->all();
        }

        if ($projects === [] && is_string($ref)) {
            return self::FAILURE;
        }

        $exit = self::SUCCESS;

        foreach ($projects as $project) {
            try {
                $operation = $backups->backup($project, 'cli', ! (bool) $this->option('only-db'));
            } catch (ProvisioningException $e) {
                $this->error("Project {$project->ref}: {$e->getMessage()}");
                $exit = self::FAILURE;

                continue;
            }

            if ($this->report($operation, $project->ref) !== self::SUCCESS) {
                $exit = self::FAILURE;
            }
        }

        return $exit;
    }
}
