<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Platform\ProjectAdministrators;
use App\Platform\Provisioning\DatabaseProvisioner;
use App\Platform\Provisioning\ProjectCommand;
use App\Platform\Provisioning\ProjectProvisioner;
use App\Platform\Provisioning\ProvisioningException;
use Throwable;

/**
 * Creates a project: registers it (provisioning), creates its login role
 * (random password, encrypted in the registry) and its database, closes the
 * database to the other roles, runs the migrations inside it, seeds its
 * reference data (roles, permissions, sidebar… no account) and makes it
 * active. `--resume` takes an interrupted creation where it stopped.
 *
 * `--admin-email` also creates the first administrator of the project once it
 * is active (as `projects:admin:create` does): its password is shown once.
 */
class ProjectsCreate extends ProjectCommand
{
    protected $signature = 'projects:create
        {ref : 20 characters a-z0-9, also the sub-domain}
        {name? : Display name (not needed with --resume)}
        {--host= : Host that selects the project, e.g. <ref>.example.com}
        {--db-host= : Host of the cluster as the application reaches it (default: the administration connection)}
        {--db-port= : Port of the cluster}
        {--db-read-host= : Host of the read replica}
        {--admin-email= : Also create the first administrator of the project (password shown once)}
        {--admin-name= : Display name of that administrator}
        {--resume : Resume the creation of this project where it failed}';

    protected $description = 'Create a project: role, database, migrations, reference data, domain';

    public function handle(ProjectProvisioner $provisioner, DatabaseProvisioner $databases, ProjectAdministrators $administrators): int
    {
        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        $ref = (string) $this->argument('ref');
        $adminEmail = ProjectAdministrators::normalizeEmail((string) $this->option('admin-email'));

        // Before anything is created: a creation never ends on a mistyped address.
        if ($adminEmail !== '' && ! ProjectAdministrators::isValidEmail($adminEmail)) {
            $this->error('The e-mail of the administrator (--admin-email) is not valid.');

            return self::FAILURE;
        }

        try {
            // Before anything connects with it: never the role of the installation.
            $provisioner->assertAdministrationRole();

            if (! $databases->capable()) {
                $this->error('The administration role (PLATFORM_ADMIN_DB_*) needs CREATEDB and CREATEROLE.');

                return self::FAILURE;
            }

            if ($this->option('resume')) {
                $project = $this->findProject($ref);
                $operation = $project === null ? null : $provisioner->unfinishedProvision($project);

                if ($operation === null) {
                    $this->error('Nothing to resume for this project.');

                    return self::FAILURE;
                }
            } else {
                $name = (string) $this->argument('name');
                $host = (string) $this->option('host');

                if ($name === '' || $host === '') {
                    $this->error('The name and --host are required.');

                    return self::FAILURE;
                }

                $operation = $provisioner->request($ref, $name, $host, [
                    'db_host' => $this->option('db-host'),
                    'db_port' => $this->option('db-port'),
                    'db_read_host' => $this->option('db-read-host'),
                ], 'console');
            }

            $code = $this->report($provisioner->run($operation), $ref);
        } catch (ProvisioningException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($code === self::FAILURE) {
            $this->line("Resume with: php artisan projects:create {$ref} --resume".($adminEmail === '' ? '' : " --admin-email={$adminEmail}"));

            return $code;
        }

        return $adminEmail === '' ? $code : $this->createAdministrator($administrators, $provisioner, $ref, $adminEmail);
    }

    /** The project is active: its first administrator, as projects:admin:create creates it. */
    private function createAdministrator(ProjectAdministrators $administrators, ProjectProvisioner $provisioner, string $ref, string $email): int
    {
        $project = $this->findProject($ref);

        if ($project === null) {
            return self::FAILURE;
        }

        $name = $this->option('admin-name');

        try {
            $password = $administrators->create($project, $email, is_string($name) ? $name : null);
        } catch (Throwable $e) {
            $this->error('The project is created, its administrator is not: '.$provisioner->describe($e, [(string) $project->db_password]));
            $this->line("Create it with: php artisan projects:admin:create {$ref} {$email}");

            return self::FAILURE;
        }

        $this->administratorCreated($project, $email, $password);

        return self::SUCCESS;
    }
}
