<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Platform\Provisioning\ProjectCommand;
use App\Projects\ProjectRegistry;
use App\Projects\ProjectSecrets;

/**
 * Gives a project its tenant of the realtime (Phoenix) server: the name the
 * server knows it by (the first label of its host, the reference of the
 * project by default) and the secret its tokens are signed with. The tenant
 * itself is created on the server by the operator, with that name and that
 * secret (--show-secret prints it once more); until then the project has no
 * realtime. --off takes the tenant away.
 */
class ProjectsRealtimeTenant extends ProjectCommand
{
    protected $signature = 'projects:realtime-tenant {ref : Reference of the project}
        {--tenant= : Name of the tenant on the realtime server (default: the reference)}
        {--show-secret : Print the JWT secret of the tenant}
        {--off : Remove the tenant of the project (no realtime)}';

    protected $description = 'Set the realtime tenant of a project and its signing secret';

    public function handle(ProjectSecrets $secrets, ProjectRegistry $registry): int
    {
        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        $project = $this->findProject((string) $this->argument('ref'));

        if ($project === null) {
            return self::FAILURE;
        }

        if ((bool) $this->option('off')) {
            $project->forceFill(['realtime_tenant' => null])->save();
            $registry->forget($registry->toProject($project));
            $this->info("Project {$project->ref}: realtime tenant removed.");

            return self::SUCCESS;
        }

        $tenant = strtolower(trim((string) ($this->option('tenant') ?: $project->ref)));

        if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?$/', $tenant) !== 1) {
            $this->error('The tenant is one host label: a-z, 0-9 and hyphens.');

            return self::FAILURE;
        }

        if ($project->newQuery()->where('realtime_tenant', $tenant)->whereKeyNot($project->id)->exists()) {
            $this->error('This tenant already belongs to another project.');

            return self::FAILURE;
        }

        $secret = $secrets->ensure($project->id, ProjectSecrets::REALTIME_JWT_SECRET, static fn (): string => bin2hex(random_bytes(32)));
        $project->forceFill(['realtime_tenant' => $tenant])->save();
        $registry->forget($registry->toProject($project));

        $this->info("Project {$project->ref}: realtime tenant {$tenant}.");

        if ((bool) $this->option('show-secret')) {
            $this->line('JWT secret of the tenant (create the tenant on the realtime server with it):');
            $this->line($secret);
        }

        return self::SUCCESS;
    }
}
