<?php

namespace SupabaseLaravel\Rls;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use SupabaseLaravel\Rls\Claims\DefaultClaimsProvider;
use SupabaseLaravel\Rls\Console\SyncGrantsCommand;
use SupabaseLaravel\Rls\Contracts\ClaimsProvider;
use SupabaseLaravel\Rls\Eloquent\PermittedColumns;
use SupabaseLaravel\Rls\Http\Middleware\ApplyRowLevelSecurity;
use SupabaseLaravel\Rls\Schema\BlueprintMacros;
use SupabaseLaravel\Rls\Schema\RlsSchema;

class RlsServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/rls.php', 'rls');

        $this->app->bind(ClaimsProvider::class, function ($app) {
            /** @var class-string<ClaimsProvider> $provider */
            $provider = $app->make(Repository::class)->get('rls.claims.provider', DefaultClaimsProvider::class);

            return $app->make($provider);
        });

        $this->app->singleton(RlsSchema::class);
        $this->app->singleton(RlsManager::class);
        $this->app->alias(RlsManager::class, 'rls');
        $this->app->scoped(PermittedColumns::class);
    }

    public function boot(Router $router): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        $router->aliasMiddleware('rls', ApplyRowLevelSecurity::class);

        BlueprintMacros::register();

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/rls.php' => config_path('rls.php')], 'rls-config');
            $this->commands([SyncGrantsCommand::class]);
        }
    }
}
