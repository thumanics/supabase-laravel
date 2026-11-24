<?php

declare(strict_types=1);

namespace App\Projects;

use RuntimeException;

/**
 * A console process started for one project (registry mode): the environment
 * variable PROJECT_REF names it and the whole command runs inside it. This is
 * how `projects:schedule-run` runs the scheduler of each project: the
 * commands the scheduler starts are processes of their own and inherit the
 * variable, so they run in the same project.
 *
 * Only an active project is entered; anything else stops the command before
 * it does anything (never a fallback to the installation or another project).
 */
class ConsoleProject
{
    public const VARIABLE = 'PROJECT_REF';

    public function __construct(
        private readonly ProjectContext $context,
        private readonly ProjectRegistry $registry,
    ) {}

    /** The reference the process was started with (the real environment, not the cached configuration). */
    public static function fromEnvironment(): ?string
    {
        $ref = getenv(self::VARIABLE);

        return is_string($ref) && $ref !== '' ? $ref : null;
    }

    public function enter(string $ref): void
    {
        if (! $this->context->isRegistry()) {
            return;
        }

        $project = $this->registry->findByRef($ref);

        if ($project === null) {
            throw new RuntimeException(self::VARIABLE.': no such project.');
        }

        if (! $project->isActive()) {
            throw new RuntimeException(self::VARIABLE.": project {$project->ref} is {$project->status}, nothing is run for it.");
        }

        $this->context->enter($project);
    }
}
