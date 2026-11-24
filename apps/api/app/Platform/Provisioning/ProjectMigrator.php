<?php

declare(strict_types=1);

namespace App\Platform\Provisioning;

use App\Projects\Project;

/**
 * Brings the database of a project to the schema of the code.
 */
interface ProjectMigrator
{
    /**
     * Runs the pending migrations inside the project.
     *
     * @return string|null name of the last migration the database has
     */
    public function migrate(Project $project): ?string;
}
