<?php

declare(strict_types=1);

namespace Tests\Feature\Platform\Support;

use App\Platform\Provisioning\ProjectSeeder;
use App\Projects\Project;
use RuntimeException;

class FakeProjectSeeder implements ProjectSeeder
{
    /** @var list<string> refs whose reference data was written, in order */
    public array $seeded = [];

    /** @var list<array{string, bool}> every call: the ref, and whether it was "only when missing" */
    public array $calls = [];

    /** Throws once for any project, then works. */
    public bool $failOnce = false;

    public function seed(Project $project, bool $onlyWhenMissing = false): bool
    {
        $this->calls[] = [$project->ref, $onlyWhenMissing];

        if ($this->failOnce) {
            $this->failOnce = false;

            throw new RuntimeException('seeding failed for '.$project->ref.' with password '.$project->dbPassword);
        }

        if ($onlyWhenMissing && in_array($project->ref, $this->seeded, true)) {
            return false;
        }

        $this->seeded[] = $project->ref;

        return true;
    }
}
