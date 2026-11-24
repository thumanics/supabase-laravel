<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Platform\ProjectAdministrators;
use App\Platform\Provisioning\ProjectCommand;
use App\Platform\Provisioning\ProjectProvisioner;
use Throwable;

/**
 * Creates an administrator of a project: a user with the `admin` role in the
 * database of that project (never a platform administrator). The password is
 * generated and shown once. Refused when the e-mail already belongs to a user
 * of the project, or when its limit of accounts is reached.
 */
class ProjectsAdminCreate extends ProjectCommand
{
    protected $signature = 'projects:admin:create {ref : Reference of the project} {email : E-mail of the administrator} {--name= : Display name (first name, then last name)}';

    protected $description = 'Create an administrator of a project (password shown once)';

    public function handle(ProjectAdministrators $administrators, ProjectProvisioner $provisioner): int
    {
        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        $project = $this->findProject((string) $this->argument('ref'));

        if ($project === null) {
            return self::FAILURE;
        }

        $email = ProjectAdministrators::normalizeEmail((string) $this->argument('email'));
        $name = $this->option('name');

        try {
            $password = $administrators->create($project, $email, is_string($name) ? $name : null);
        } catch (Throwable $e) {
            // Ours as is; anything else (the database of the project cannot be reached) without a secret.
            $this->error($provisioner->describe($e, [(string) $project->db_password]));

            return self::FAILURE;
        }

        $this->administratorCreated($project, $email, $password);

        return self::SUCCESS;
    }
}
