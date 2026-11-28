<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Platform\PlatformApiKeys;
use App\Projects\Project;
use App\Projects\RegistryDatabase;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Throwable;

class PlatformKeyCreate extends Command
{
    protected $signature = 'platform:key:create {name : Label of the key} {--expires= : Expiry date (any date string, e.g. 2027-01-31)}
        {--scope=* : Scope of the key (repeatable): projects:read, projects:write, keys:manage, backups:read, backups:write, settings:write, usage:read; * for everything}
        {--project=* : Restrict the key to this project ref (repeatable)}';

    protected $description = 'Create an API key of the platform management API (shown once)';

    public function handle(PlatformApiKeys $keys): int
    {
        if (! app(RegistryDatabase::class)->isSafe()) {
            $this->error(RegistryDatabase::refusal());

            return self::FAILURE;
        }

        $expiresAt = null;
        $option = $this->option('expires');

        if (is_string($option) && $option !== '') {
            try {
                $expiresAt = Carbon::parse($option);
            } catch (Throwable) {
                $this->error('The expiry date is not a valid date.');

                return self::FAILURE;
            }

            if ($expiresAt->isPast()) {
                $this->error('The expiry date is in the past.');

                return self::FAILURE;
            }
        }

        $name = trim((string) $this->argument('name'));

        if ($name === '' || mb_strlen($name) > 255) {
            $this->error('The name is required (255 characters at most).');

            return self::FAILURE;
        }

        $scopes = array_values(array_filter(array_map(trim(...), (array) $this->option('scope')), fn (string $s): bool => $s !== ''));

        foreach ($scopes as $scope) {
            if (! PlatformApiKeys::isKnownScope($scope)) {
                $this->error('Unknown scope "'.$scope.'". Known: *, '.implode(', ', PlatformApiKeys::SCOPES).'.');

                return self::FAILURE;
            }
        }

        $refs = array_values(array_filter(array_map(trim(...), (array) $this->option('project')), fn (string $r): bool => $r !== ''));

        foreach ($refs as $ref) {
            if (! Project::isValidRef($ref)) {
                $this->error('"'.$ref.'" is not a valid project ref.');

                return self::FAILURE;
            }
        }

        [$record, $key] = $keys->create($name, $expiresAt, $scopes === [] ? ['*'] : $scopes, $refs);

        $this->line('Platform API key "'.$record->name.'" created. It is shown once, store it now:');
        $this->line($key);

        return self::SUCCESS;
    }
}
