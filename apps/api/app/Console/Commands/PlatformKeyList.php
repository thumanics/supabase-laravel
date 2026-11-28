<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\PlatformApiKey;
use Illuminate\Console\Command;

class PlatformKeyList extends Command
{
    protected $signature = 'platform:key:list';

    protected $description = 'List the API keys of the platform management API (prefix only)';

    public function handle(): int
    {
        $rows = PlatformApiKey::query()->orderBy('id')->get()->map(fn (PlatformApiKey $k): array => [
            $k->prefix,
            $k->name,
            $k->revoked_at !== null ? 'revoked' : ($k->isExpired() ? 'expired' : 'active'),
            implode(',', $k->scopes ?? []) ?: '-',
            implode(',', $k->project_refs ?? []) ?: 'all',
            $k->expires_at?->toDateTimeString() ?? '-',
            $k->last_used_at?->toDateTimeString() ?? '-',
        ])->all();

        $this->table(['Prefix', 'Name', 'State', 'Scopes', 'Projects', 'Expires', 'Last used'], $rows);

        return self::SUCCESS;
    }
}
