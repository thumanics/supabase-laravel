<?php

declare(strict_types=1);

namespace App\Projects;

/**
 * Which project serves a host. In single mode the answer is always the
 * installation itself and the registry is never read; in registry mode the
 * host is looked up in the platform registry.
 */
class ProjectResolver
{
    public function __construct(
        private readonly ProjectContext $context,
        private readonly ProjectRegistry $registry,
    ) {}

    public function forHost(string $host): ?Project
    {
        if (! $this->context->isRegistry()) {
            return $this->context->base();
        }

        return $this->registry->findByHost($host);
    }
}
