<?php

declare(strict_types=1);

namespace App\Projects;

use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectDomain;
use App\Platform\PlatformLimits;
use Illuminate\Contracts\Cache\Repository as Cache;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Encryption\Encrypter;
use Throwable;

/**
 * Reads the projects of the platform registry (connection `platform`). Only
 * used in registry mode: in single mode nothing instantiates a query here.
 *
 * A host -> project resolution is cached (projects.host_cache_ttl, 60 s) with
 * the database password encrypted; a host that is unknown is not cached.
 */
class ProjectRegistry
{
    public const CACHE_PREFIX = 'platform.project-host.';

    public function __construct(
        private readonly Cache $cache,
        private readonly Config $config,
        private readonly Encrypter $encrypter,
    ) {}

    public function findByHost(string $host): ?Project
    {
        $host = strtolower(trim($host));

        if ($host === '') {
            return null;
        }

        $key = self::CACHE_PREFIX.$host;
        $cached = $this->cache->get($key);

        $hit = is_array($cached) ? $this->fromCache($cached) : null;

        if ($hit !== null) {
            return $hit;
        }

        $domain = ProjectDomain::query()->where('host', $host)->first();
        $record = $domain === null ? null : PlatformProject::query()->find($domain->project_id);

        if ($record === null) {
            return null;
        }

        $project = $this->toProject($record);
        $this->cache->put($key, $this->toCache($project), max(1, (int) $this->config->get('projects.host_cache_ttl', 60)));

        return $project;
    }

    public function findByRef(string $ref): ?Project
    {
        if (! Project::isValidRef($ref)) {
            return null;
        }

        $record = PlatformProject::query()->where('ref', $ref)->first();

        return $record === null ? null : $this->toProject($record);
    }

    /**
     * Forgets the cached resolution of the hosts of a project (to call at every change of the project).
     */
    public function forget(Project $project): void
    {
        foreach ($project->domains as $host) {
            $this->cache->forget(self::CACHE_PREFIX.strtolower($host));
        }
    }

    public function toProject(PlatformProject $record): Project
    {
        $record->loadMissing(['domains', 'origins']);

        $origins = $record->origins;

        return new Project(
            id: $record->id,
            ref: $record->ref,
            name: $record->name,
            status: $record->status,
            dbHost: $record->db_host,
            dbPort: $record->db_port,
            dbName: $record->db_name,
            dbUsername: $record->db_username,
            dbPassword: $record->db_password,
            dbReadHost: $record->db_read_host,
            storageRoot: $record->storage_root,
            cachePrefix: $record->cache_prefix,
            issuer: $record->jwt_issuer,
            corsOrigins: array_values($origins->where('kind', 'cors')->pluck('origin')->all()),
            statefulDomains: array_values($origins->where('kind', 'stateful')->pluck('origin')->all()),
            realtimeTenant: $record->realtime_tenant,
            domains: array_values($record->domains->sortByDesc('is_primary')->pluck('host')->all()),
            limits: app(PlatformLimits::class)->effective($record),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function toCache(Project $project): array
    {
        return [
            'id' => $project->id,
            'ref' => $project->ref,
            'name' => $project->name,
            'status' => $project->status,
            'db' => [$project->dbHost, $project->dbPort, $project->dbName, $project->dbUsername, $project->dbReadHost],
            'password' => $project->dbPassword === null ? null : $this->encrypter->encryptString($project->dbPassword),
            'storage_root' => $project->storageRoot,
            'cache_prefix' => $project->cachePrefix,
            'issuer' => $project->issuer,
            'cors' => $project->corsOrigins,
            'stateful' => $project->statefulDomains,
            'tenant' => $project->realtimeTenant,
            'domains' => $project->domains,
            'limits' => $project->limits,
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fromCache(array $data): ?Project
    {
        try {
            [$host, $port, $name, $username, $read] = $data['db'];

            return new Project(
                id: $data['id'],
                ref: $data['ref'],
                name: $data['name'],
                status: $data['status'],
                dbHost: $host,
                dbPort: $port,
                dbName: $name,
                dbUsername: $username,
                dbPassword: $data['password'] === null ? null : $this->encrypter->decryptString($data['password']),
                dbReadHost: $read,
                storageRoot: $data['storage_root'],
                cachePrefix: $data['cache_prefix'],
                issuer: $data['issuer'],
                corsOrigins: $data['cors'],
                statefulDomains: $data['stateful'],
                realtimeTenant: $data['tenant'],
                domains: $data['domains'],
                limits: is_array($data['limits'] ?? null) ? $data['limits'] : [],
            );
        } catch (Throwable) {
            return null;
        }
    }
}
