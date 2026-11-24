<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\Support;

use App\Platform\Provisioning\ProjectMigrator;
use App\Projects\Project;
use RuntimeException;

class FakeProjectMigrator implements ProjectMigrator
{
    /** @var list<string> refs migrated, in order */
    public array $migrated = [];

    /** @var list<string> refs whose migration throws (every time) */
    public array $failFor = [];

    /** Throws once for any project, then works. */
    public bool $failOnce = false;

    public string $last = '2026_11_23_999999_last_migration';

    public function migrate(Project $project): ?string
    {
        if ($this->failOnce || in_array($project->ref, $this->failFor, true)) {
            $this->failOnce = false;

            throw new RuntimeException('migration failed for '.$project->ref.' with password '.$project->dbPassword);
        }

        $this->migrated[] = $project->ref;

        return $this->last;
    }
}
