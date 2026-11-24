<?php

declare(strict_types=1);

namespace App\Platform\Provisioning;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectOperation;
use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Projects\RegistryDatabase;
use Illuminate\Console\Command;

/**
 * Base of the `projects:*` commands: they only work in registry mode, with a
 * registry that lives in a database of its own.
 */
abstract class ProjectCommand extends Command
{
    protected function registryReady(): bool
    {
        if (! app(ProjectContext::class)->isRegistry()) {
            $this->error('This command needs PROJECTS_MODE=registry.');

            return false;
        }

        if (! app(RegistryDatabase::class)->isSafe()) {
            $this->error(RegistryDatabase::refusal());

            return false;
        }

        return true;
    }

    protected function findProject(string $ref): ?PlatformProject
    {
        $project = Project::isValidRef($ref) ? PlatformProject::query()->where('ref', $ref)->first() : null;

        if ($project === null) {
            $this->error('No such project.');
        }

        return $project;
    }

    /** Prints the outcome of an operation; the exit code of the command. */
    protected function report(ProjectOperation $operation, string $ref): int
    {
        if ($operation->status === 'done') {
            $this->info("Project {$ref}: {$operation->type} done (operation {$operation->id}).");

            return self::SUCCESS;
        }

        $this->error("Project {$ref}: {$operation->type} {$operation->status} after step ".($operation->step ?? '-')." (operation {$operation->id}): {$operation->error}");

        return self::FAILURE;
    }
}
