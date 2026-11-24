<?php

declare(strict_types=1);

namespace App\Platform\Provisioning;

use App\Projects\Project;
use App\Projects\ProjectContext;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Spatie\Permission\PermissionRegistrar;

/**
 * `php artisan db:seed --class=ReferenceDataSeeder --force` inside the project
 * (ProjectContext::run), as the migrations are run: the default connection is
 * the database of the project meanwhile. Never DatabaseSeeder: the accounts
 * of the installation (ADMIN_EMAIL / ADMIN_PASSWORD, the demonstration users)
 * do not belong to a project.
 */
class ArtisanProjectSeeder implements ProjectSeeder
{
    public function __construct(
        private readonly Application $app,
        private readonly ProjectContext $context,
        private readonly DatabaseManager $db,
    ) {}

    public function seed(Project $project, bool $onlyWhenMissing = false): bool
    {
        if (! $this->context->isRegistry()) {
            // In single mode a switch is not applied: the seeders would run on the installation.
            throw new ProvisioningException('registry_mode_required', 'Seeding a project needs PROJECTS_MODE=registry.');
        }

        return $this->context->run($project, function () use ($onlyWhenMissing): bool {
            if ($onlyWhenMissing && $this->seeded()) {
                return false;
            }

            // All or nothing: a seeding that stops half-way leaves no role
            // behind, so the database still reads as "never seeded" and the
            // next migration of the project seeds it in full.
            $this->db->connection()->transaction(function (): void {
                $code = $this->app->make(Kernel::class)->call('db:seed', ['--class' => ReferenceDataSeeder::class, '--force' => true]);

                if ($code !== 0) {
                    throw new ProvisioningException('seed', 'The seeding of the reference data ended with exit code '.$code.'.');
                }
            });

            $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();

            return true;
        });
    }

    /**
     * The test `app:init` uses for the installation: a database without any
     * role was never seeded.
     */
    private function seeded(): bool
    {
        return $this->db->connection()->table((string) $this->app->make('config')->get('permission.table_names.roles', 'roles'))->exists();
    }
}
