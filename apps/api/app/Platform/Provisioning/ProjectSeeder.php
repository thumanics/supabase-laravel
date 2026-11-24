<?php

declare(strict_types=1);

namespace App\Platform\Provisioning;

use App\Projects\Project;

/**
 * Gives the database of a project its reference data (roles, permissions,
 * sidebar, countries, languages, translations, default preferences): what the
 * installation gets from `app:init`, without any account.
 */
interface ProjectSeeder
{
    /**
     * Seeds the reference data inside the project. Safe to repeat.
     *
     * @param  bool  $onlyWhenMissing  leave a database that already has its roles untouched
     * @return bool whether the seeders ran
     */
    public function seed(Project $project, bool $onlyWhenMissing = false): bool;
}
