<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectDomain;
use App\Models\Platform\ProjectOrigin;
use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Projects\RegistryDatabase;
use Illuminate\Console\Command;

/**
 * Creates the registry of the projects (connection `platform`) and registers
 * the current installation in it as the first project, with the values of
 * the configuration (database, storage root, cache prefix, issuer, hosts,
 * origins). Safe to run again: the registry is migrated only where it is
 * behind, and what exists is never overwritten (an administrator may have
 * changed it).
 *
 * It does not switch the installation to registry mode: PROJECTS_MODE does.
 */
class PlatformInstall extends Command
{
    protected $signature = 'platform:install';

    protected $description = 'Create the projects registry and register the current installation as project 1';

    public function handle(ProjectContext $context): int
    {
        if (! app(RegistryDatabase::class)->isSafe()) {
            $this->error(RegistryDatabase::refusal());

            return self::FAILURE;
        }

        $this->call('migrate', [
            '--database' => 'platform',
            '--path' => 'database/migrations/platform',
            '--force' => true,
        ]);

        $base = $context->base();

        if (! Project::isValidRef($base->ref) || $base->dbName === '') {
            $this->error('The configuration does not describe a database: nothing registered.');

            return self::FAILURE;
        }

        $record = PlatformProject::query()->where('ref', $base->ref)->first();
        $created = $record === null;

        if ($record === null) {
            $record = PlatformProject::query()->create([
                'ref' => $base->ref,
                'name' => $base->name,
                'status' => Project::STATUS_ACTIVE,
                'db_host' => $base->dbHost,
                'db_port' => $base->dbPort,
                'db_name' => $base->dbName,
                'db_username' => $base->dbUsername,
                'db_password' => $base->dbPassword,
                'db_read_host' => $base->dbReadHost,
                'storage_root' => $base->storageRoot,
                'cache_prefix' => $base->cachePrefix,
                'jwt_issuer' => $base->issuer,
                'realtime_tenant' => $base->realtimeTenant,
            ]);
        }

        foreach ($base->domains as $index => $host) {
            $domain = ProjectDomain::query()->firstOrCreate(
                ['host' => $host],
                ['project_id' => $record->id, 'kind' => 'platform', 'is_primary' => $index === 0],
            );

            if ($domain->project_id !== $record->id) {
                $this->warn("Host {$host} already belongs to another project: kept as is.");
            }
        }

        foreach (['cors' => $base->corsOrigins, 'stateful' => $base->statefulDomains] as $kind => $origins) {
            foreach ($origins as $origin) {
                ProjectOrigin::query()->firstOrCreate(['project_id' => $record->id, 'kind' => $kind, 'origin' => $origin]);
            }
        }

        $this->info(($created ? 'Registered' : 'Already registered').": project {$record->id} (ref {$record->ref}).");

        return self::SUCCESS;
    }
}
