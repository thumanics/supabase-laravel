<?php

declare(strict_types=1);

namespace App\Projects;

use Illuminate\Contracts\Config\Repository as Config;

/**
 * Where the platform registry lives. It must not be the database of the
 * installation (project 1): its administrators reach that database through
 * the SQL editor, so they could read the registry (every project's
 * coordinates, the key hashes) and, with SQL writes on, forge a platform key.
 * Registry mode, `platform:install` and `platform:key:create` refuse a shared
 * database unless `projects.allow_shared_registry` (the test suite only).
 */
class RegistryDatabase
{
    public function __construct(private readonly Config $config) {}

    public function isSafe(): bool
    {
        return (bool) $this->config->get('projects.allow_shared_registry', false) || ! $this->sharesProjectDatabase();
    }

    public function sharesProjectDatabase(): bool
    {
        $platform = (array) $this->config->get('database.connections.platform', []);
        $project = (array) $this->config->get('database.connections.'.$this->config->get('database.default'), []);

        $target = static fn (array $connection): string => strtolower(implode('|', [
            trim((string) ($connection['host'] ?? '')),
            (string) ($connection['port'] ?? ''),
            trim((string) ($connection['database'] ?? '')),
        ]));

        return $target($platform) === $target($project);
    }

    public static function refusal(): string
    {
        return 'The platform registry shares the database of the installation: set PLATFORM_DB_DATABASE (and a PLATFORM_DB_USERNAME with no right on the project databases).';
    }
}
