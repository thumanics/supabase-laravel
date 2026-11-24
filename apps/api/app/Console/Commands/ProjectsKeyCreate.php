<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\ProjectApiKey;
use App\Platform\ProjectApiKeys;
use App\Platform\Provisioning\ProjectCommand;
use Illuminate\Support\Carbon;
use Throwable;

class ProjectsKeyCreate extends ProjectCommand
{
    protected $signature = 'projects:key:create {ref : Reference of the project} {name : Label of the key}
        {--kind=publishable : publishable (clients) or secret (server to server)}
        {--expires= : Expiry date (any date string, e.g. 2027-01-31)}';

    protected $description = 'Create an API key of a project (shown once)';

    public function handle(ProjectApiKeys $keys): int
    {
        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        $project = $this->findProject((string) $this->argument('ref'));

        if ($project === null) {
            return self::FAILURE;
        }

        $kind = (string) $this->option('kind');

        if (! in_array($kind, [ProjectApiKey::PUBLISHABLE, ProjectApiKey::SECRET], true)) {
            $this->error('The kind is publishable or secret.');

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

        [$record, $key] = $keys->create($project->id, $kind, $name, $expiresAt);

        $this->line(ucfirst($record->kind).' key "'.$record->name.'" of project '.$project->ref.' created. It is shown once, store it now:');
        $this->line($key);

        return self::SUCCESS;
    }
}
