<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use SupabaseLaravel\Sync\Console\EpochCommand;
use SupabaseLaravel\Sync\Console\InstallCommand;
use SupabaseLaravel\Sync\Console\PruneCommand;
use SupabaseLaravel\Sync\Http\Controllers\PullController;

/**
 * Offline synchronisation of the Data API: the change journal and the
 * incremental pull. The route carries the Data API's middleware (its
 * authentication gates and Row Level Security), so a caller reaches through
 * it what GET /rest/v1 would show them and nothing else.
 */
class SyncServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/sync.php', 'sync');
    }

    public function boot(Router $router): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/sync.php' => config_path('sync.php')], 'sync-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'sync-migrations');
            $this->commands([InstallCommand::class, PruneCommand::class, EpochCommand::class]);
        }

        RateLimiter::for('sync', fn (Request $request): Limit => Limit::perMinute(max(1, (int) config('sync.rate_limit', 120)))
            ->by('sync|'.($request->user()?->getAuthIdentifier() ?: 'guest|'.$request->ip())));

        if (config('sync.enabled') && ! $this->app->routesAreCached()) {
            $this->registerRoute($router);
            $this->registerCors();
        }
    }

    /**
     * GET /{prefix}/pull. In order: error shape, the endpoint's own
     * middleware, its rate limit, then the Data API's authenticated stack and
     * Row Level Security: every table of the pull is read under the caller's
     * role and claims.
     */
    private function registerRoute(Router $router): void
    {
        $prefix = trim((string) config('sync.prefix', 'sync/v1'), '/');

        $router->get($prefix.'/pull', PullController::class)
            ->name('sync.pull')
            ->middleware([
                ...(array) config('sync.middleware', []),
                'throttle:sync',
                ...(array) config('rest.auth_middleware', []),
                ...(array) config('rest.rls_middleware', []),
            ]);
    }

    /**
     * Cross-origin SPA: the endpoint joins the CORS paths, as the other
     * packages do for their own routes.
     */
    private function registerCors(): void
    {
        $paths = (array) config('cors.paths', []);
        $path = trim((string) config('sync.prefix', 'sync/v1'), '/').'/*';

        if (! in_array($path, $paths, true) && ! in_array('sync/*', $paths, true)) {
            config(['cors.paths' => array_merge($paths, [$path])]);
        }
    }
}
