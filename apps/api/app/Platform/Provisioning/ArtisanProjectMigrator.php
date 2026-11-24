<?php

declare(strict_types=1);

namespace App\Platform\Provisioning;

use App\Projects\Project;
use App\Projects\ProjectContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application;

/**
 * `php artisan migrate --force` inside the project (ProjectContext::run): the
 * default connection is the database of the project while it runs, and the
 * previous context comes back afterwards, also when a migration throws.
 */
class ArtisanProjectMigrator implements ProjectMigrator
{
    public function __construct(
        private readonly Application $app,
        private readonly ProjectContext $context,
    ) {}

    public function migrate(Project $project): ?string
    {
        if (! $this->context->isRegistry()) {
            // In single mode a switch is not applied: the migrations would run on the installation.
            throw new ProvisioningException('registry_mode_required', 'Migrating a project needs PROJECTS_MODE=registry.');
        }

        return $this->context->run($project, function (): ?string {
            $code = $this->app->make(Kernel::class)->call('migrate', ['--force' => true]);

            if ($code !== 0) {
                throw new ProvisioningException('migrate', 'The migrations ended with exit code '.$code.'.');
            }

            $ran = $this->app->make('migration.repository')->getRan();
            $last = end($ran);

            return is_string($last) ? $last : null;
        });
    }
}
