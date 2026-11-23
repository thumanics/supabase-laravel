<?php

declare(strict_types=1);

namespace App\Providers;

use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use App\Projects\ProjectResolver;
use Illuminate\Support\ServiceProvider;

/**
 * Hosting several projects (docs/conception-multi-projets.md). Registers the
 * services only: nothing is built, read or connected before it is used, so in
 * single mode (the default) the application behaves as before.
 */
class ProjectsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // One per process: it holds the stack of the projects entered.
        $this->app->singleton(ProjectContext::class);
        $this->app->singleton(ProjectRegistry::class);
        $this->app->singleton(ProjectResolver::class);
    }
}
