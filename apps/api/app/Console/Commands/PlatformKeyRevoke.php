<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\PlatformApiKey;
use App\Platform\PlatformApiKeys;
use Illuminate\Console\Command;

class PlatformKeyRevoke extends Command
{
    protected $signature = 'platform:key:revoke {prefix : Prefix of the key, as platform:key:list shows it}';

    protected $description = 'Revoke an API key of the platform management API';

    public function handle(PlatformApiKeys $keys): int
    {
        $key = PlatformApiKey::query()->where('prefix', trim((string) $this->argument('prefix')))->first();

        if ($key === null) {
            $this->error('No key has this prefix.');

            return self::FAILURE;
        }

        if ($key->isRevoked()) {
            $this->warn('This key is already revoked.');

            return self::SUCCESS;
        }

        $keys->revoke($key);
        $this->info('Key '.$key->prefix.' revoked.');

        return self::SUCCESS;
    }
}
