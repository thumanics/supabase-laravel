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
use SupabaseLaravel\Sync\Console\StatusCommand;
use SupabaseLaravel\Sync\Http\Controllers\PullController;
use SupabaseLaravel\Sync\Http\Controllers\PushController;
use SupabaseLaravel\Sync\Http\Controllers\ReserveController;
use SupabaseLaravel\Sync\Http\Controllers\VisibleController;
use SupabaseLaravel\Sync\Http\Middleware\RefusalReason;
use SupabaseLaravel\Sync\Push\PushTables;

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
        // One per request: the writable columns of a model are read once.
        $this->app->scoped(PushTables::class);
    }

    public function boot(Router $router): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/sync.php' => config_path('sync.php')], 'sync-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'sync-migrations');
            $this->commands([InstallCommand::class, PruneCommand::class, EpochCommand::class, StatusCommand::class]);
        }

        // Three distinct per-account budgets (step 6), each counted AFTER the
        // authentication middleware so the key is the authenticated account, on
        // top of the `api` group's own per-account budget (a request spends from
        // both): `sync` = pulls (and, in the browser, the sweeps of the Data API
        // spend `api` only), `sync-push` = push batches, `sync-reserve` = id
        // blocks. See config/sync.php.
        RateLimiter::for('sync', fn (Request $request): Limit => Limit::perMinute(max(1, (int) config('sync.rate_limit', 120)))
            ->by('sync|'.($request->user()?->getAuthIdentifier() ?: 'guest|'.$request->ip())));

        // Counted per signed-in caller: the limiter runs AFTER the authentication
        // middleware, so the key is the account that was authenticated for this
        // request, never a guess made before it.
        RateLimiter::for('sync-push', fn (Request $request): Limit => Limit::perMinute(max(1, (int) config('sync.push.rate_limit', 30)))
            ->by('sync-push|'.($request->user()?->getAuthIdentifier() ?: 'guest|'.$request->ip())));

        RateLimiter::for('sync-reserve', fn (Request $request): Limit => Limit::perMinute(max(1, (int) config('sync.reserve.rate_limit', 10)))
            ->by('sync-reserve|'.($request->user()?->getAuthIdentifier() ?: 'guest|'.$request->ip())));

        if (config('sync.enabled') && ! $this->app->routesAreCached()) {
            $this->registerRoute($router);
            $this->registerCors();
        }
    }

    /**
     * GET /{prefix}/pull, POST /{prefix}/push and POST /{prefix}/reserve. In order: error shape, the endpoint's own
     * middleware, its rate limit, then the Data API's authenticated stack and
     * Row Level Security: every table of the pull is read under the caller's
     * role and claims.
     */
    private function registerRoute(Router $router): void
    {
        $prefix = trim((string) config('sync.prefix', 'sync/v1'), '/');

        // Outermost: it tells the device why a refusal happened (`reason`).
        $router->get($prefix.'/pull', PullController::class)
            ->name('sync.pull')
            ->middleware([
                RefusalReason::class,
                ...(array) config('sync.middleware', []),
                ...(array) config('rest.auth_middleware', []),
                'throttle:sync',
                ...(array) config('rest.rls_middleware', []),
            ]);

        // Which of the keys a device holds it still sees, for a table the application serves itself.
        $router->get($prefix.'/visible', VisibleController::class)
            ->name('sync.visible')
            ->middleware([
                RefusalReason::class,
                ...(array) config('sync.middleware', []),
                ...(array) config('rest.auth_middleware', []),
                'throttle:sync',
                ...(array) config('rest.rls_middleware', []),
            ]);

        if (config('sync.push.enabled')) {
            $router->post($prefix.'/push', PushController::class)
                ->name('sync.push')
                ->middleware([
                    RefusalReason::class,
                    ...(array) config('sync.middleware', []),
                    // The Data API's authenticated stack (session or token, CSRF for a
                    // cookie session through the `api` group, blocked / unverified /
                    // OTP gates): a refused account never reaches a mutation.
                    ...(array) config('rest.auth_middleware', []),
                    'throttle:sync-push',
                    ...(array) config('rest.rls_middleware', []),
                ]);

            // Identifiers for the rows a device creates offline: same stack, its own limiter.
            $router->post($prefix.'/reserve', ReserveController::class)
                ->name('sync.reserve')
                ->middleware([
                    RefusalReason::class,
                    ...(array) config('sync.middleware', []),
                    ...(array) config('rest.auth_middleware', []),
                    'throttle:sync-reserve',
                    ...(array) config('rest.rls_middleware', []),
                ]);
        }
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
