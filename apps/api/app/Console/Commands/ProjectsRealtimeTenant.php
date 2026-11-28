<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\PlatformProject;
use App\Platform\Provisioning\ProjectCommand;
use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use App\Projects\ProjectSecrets;
use App\Services\Chat\PhoenixRealtime;
use App\Services\Chat\PhoenixTenant;
use RuntimeException;

/**
 * Gives a project its tenant of the realtime (Phoenix) server: the name the
 * server knows it by (the first label of its host, the reference of the
 * project by default) and the secret its tokens are signed with. The tenant
 * itself is created on the server by the operator, with that name and that
 * secret (--show-secret prints it once more); until then the project has no
 * realtime. --off takes the tenant away.
 *
 * Once the tenant exists on the server:
 * - --sync pushes the JWKS of the project to the tenant (the server then
 *   also verifies the ES256 access tokens of the project, those a stock
 *
 *   @supabase/supabase-js client sends); again after every new signing key;
 * - --anon-key prints the anon key of the tenant (what a stock client
 *   presents as `apikey` to the socket);
 * - --policies re-creates the realtime.messages policies of the application
 *   in the database of the project (after the first start of the server,
 *   which creates that table).
 */
class ProjectsRealtimeTenant extends ProjectCommand
{
    protected $signature = 'projects:realtime-tenant {ref : Reference of the project}
        {--tenant= : Name of the tenant on the realtime server (default: the current one, else the reference)}
        {--show-secret : Print the JWT secret of the tenant}
        {--sync : Push the JWKS of the project to its tenant on the realtime server}
        {--anon-key : Print the anon key of the tenant (the apikey of a stock supabase-js client)}
        {--policies : Re-create the realtime.messages policies of the application in the project database}
        {--off : Remove the tenant of the project (no realtime)}';

    protected $description = 'Set the realtime tenant of a project and its signing secret';

    public function handle(ProjectSecrets $secrets, ProjectRegistry $registry, ProjectContext $context): int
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

        $tenant = strtolower(trim((string) ($this->option('tenant') ?: ($project->realtime_tenant ?: $project->ref))));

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
        $this->warnAboutHosts($project, $tenant);

        if ((bool) $this->option('show-secret')) {
            $this->line('JWT secret of the tenant (create the tenant on the realtime server with it):');
            $this->line($secret);
        }

        return $this->onTheServer($context, $registry, $project);
    }

    /**
     * --sync, --anon-key and --policies, inside the project (its secret, its
     * keyring, its database).
     */
    private function onTheServer(ProjectContext $context, ProjectRegistry $registry, PlatformProject $project): int
    {
        if (! (bool) $this->option('sync') && ! (bool) $this->option('anon-key') && ! (bool) $this->option('policies')) {
            return self::SUCCESS;
        }

        return $context->run($registry->toProject($project->refresh()), function () use ($project): int {
            if ((bool) $this->option('sync')) {
                try {
                    $synced = app(PhoenixTenant::class)->sync();
                } catch (RuntimeException $exception) {
                    $this->error($exception->getMessage());

                    return self::FAILURE;
                }

                $this->info("Tenant {$synced['tenant']} updated: JWKS (".count($synced['kids']).' key(s)) of the project.');
            }

            if ((bool) $this->option('policies')) {
                $this->line(app(PhoenixTenant::class)->applyPolicies()
                    ? "Policies of realtime.messages re-created in the database of {$project->ref}."
                    : 'No realtime.messages table yet: start the realtime server on this database first.');
            }

            if ((bool) $this->option('anon-key')) {
                $this->line('Anon key of the tenant (the apikey of a stock supabase-js client; public, like a publishable key):');
                $this->line(app(PhoenixRealtime::class)->anonKey());
            }

            return self::SUCCESS;
        });
    }

    /**
     * A front relaying the socket keeps the Host of the visitor, and the
     * server takes the tenant from its first label: a tenant that starts no
     * host of the project is only reached with a fixed APP_REALTIME_TENANT.
     */
    private function warnAboutHosts(PlatformProject $project, string $tenant): void
    {
        $hosts = $project->domains()->pluck('host')->map(static fn (mixed $host): string => strtolower((string) $host));

        if ($hosts->isNotEmpty() && ! $hosts->contains(static fn (string $host): bool => explode('.', $host)[0] === $tenant)) {
            $this->warn("No host of the project starts with {$tenant}: a stock supabase-js client reaches this tenant only through a host that does (the realtime server reads its tenant from the first label of the host).");
        }
    }
}
