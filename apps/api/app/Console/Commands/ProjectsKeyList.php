<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\ProjectApiKey;
use App\Platform\Provisioning\ProjectCommand;

class ProjectsKeyList extends ProjectCommand
{
    protected $signature = 'projects:key:list {ref : Reference of the project}';

    protected $description = 'List the API keys of a project (prefix only, never the key)';

    public function handle(): int
    {
        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        $project = $this->findProject((string) $this->argument('ref'));

        if ($project === null) {
            return self::FAILURE;
        }

        $this->table(
            ['prefix', 'kind', 'name', 'last used', 'expires', 'revoked'],
            ProjectApiKey::query()->where('project_id', $project->id)->orderBy('id')->get()->map(fn (ProjectApiKey $key): array => [
                $key->prefix, $key->kind, $key->name,
                $key->last_used_at?->toDateTimeString() ?? '-',
                $key->expires_at?->toDateTimeString() ?? '-',
                $key->revoked_at?->toDateTimeString() ?? '-',
            ])->all(),
        );

        return self::SUCCESS;
    }
}
