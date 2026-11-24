<?php

declare(strict_types=1);

namespace App\Branches;

use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use Closure;
use Illuminate\Console\Command;

/**
 * Shared by the `branches:*` commands. In single mode they work on the
 * installation; in registry mode `--project=<ref>` names the project whose
 * branches are meant, and the command runs inside it.
 */
abstract class BranchCommand extends Command
{
    /**
     * @param  Closure(BranchManager): int  $work
     */
    protected function inProject(Closure $work): int
    {
        $context = $this->laravel->make(ProjectContext::class);
        $run = function () use ($work): int {
            try {
                return $work($this->laravel->make(BranchManager::class));
            } catch (BranchException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        };

        if (! $context->isRegistry()) {
            return $run();
        }

        $ref = $this->option('project');

        if (! is_string($ref) || $ref === '') {
            $this->error('In registry mode, name the project: --project=<ref>.');

            return self::FAILURE;
        }

        $project = $this->laravel->make(ProjectRegistry::class)->findByRef($ref);

        if ($project === null) {
            $this->error("No project {$ref}.");

            return self::FAILURE;
        }

        return $context->run($project, $run);
    }
}
