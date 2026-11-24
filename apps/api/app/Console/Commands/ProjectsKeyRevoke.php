<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\ProjectApiKey;
use App\Platform\ProjectApiKeys;
use App\Platform\Provisioning\ProjectCommand;

class ProjectsKeyRevoke extends ProjectCommand
{
    protected $signature = 'projects:key:revoke {prefix : Prefix of the key, as listed by projects:key:list}';

    protected $description = 'Revoke an API key of a project (immediate)';

    public function handle(ProjectApiKeys $keys): int
    {
        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        $key = ProjectApiKey::query()->where('prefix', (string) $this->argument('prefix'))->first();

        if ($key === null) {
            $this->error('No such key.');

            return self::FAILURE;
        }

        $keys->revoke($key);
        $this->info("Key {$key->prefix} revoked.");

        return self::SUCCESS;
    }
}
