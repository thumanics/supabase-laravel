<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Source;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Container\Container;

/**
 * The tables of `sync.sources` (table => SyncSource class): synchronised
 * tables that have no Data API resource.
 */
class Sources
{
    public function __construct(
        private readonly Repository $config,
        private readonly Container $container,
    ) {}

    public function has(string $table): bool
    {
        $class = $this->config->get("sync.sources.{$table}");

        return is_string($class) && is_a($class, SyncSource::class, true);
    }

    public function for(string $table): ?SyncSource
    {
        if (! $this->has($table)) {
            return null;
        }

        /** @var SyncSource */
        return $this->container->make((string) $this->config->get("sync.sources.{$table}"));
    }
}
