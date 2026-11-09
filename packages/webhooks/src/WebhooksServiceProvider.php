<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use SupabaseLaravel\Realtime\Broadcasting\ChangeDispatcher;
use SupabaseLaravel\Webhooks\Console\PruneDeliveriesCommand;
use SupabaseLaravel\Webhooks\Console\SweepDeliveriesCommand;
use SupabaseLaravel\Webhooks\Delivery\ChangeWebhookConsumer;
use SupabaseLaravel\Webhooks\Delivery\WebhookDeliverer;
use SupabaseLaravel\Webhooks\Support\UrlPolicy;

class WebhooksServiceProvider extends ServiceProvider
{
    public const ABILITY = 'manage-webhooks';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/webhooks.php', 'webhooks');

        $this->app->singleton(UrlPolicy::class);
        $this->app->singleton(ChangeWebhookConsumer::class);
        $this->app->singleton(WebhookDeliverer::class);

        // Plug into the realtime outbox consumer the moment it is built
        // (singleton: once), without resolving it eagerly at boot.
        $this->app->afterResolving(ChangeDispatcher::class, function (ChangeDispatcher $dispatcher): void {
            if ((bool) config('webhooks.enabled', true)) {
                $dispatcher->addConsumer($this->app->make(ChangeWebhookConsumer::class));
            }
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/webhooks.php' => config_path('webhooks.php')], 'webhooks-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'webhooks-migrations');
            $this->commands([PruneDeliveriesCommand::class, SweepDeliveriesCommand::class]);

            // Orphaned pending rows (worker killed, queue entry lost) are
            // re-queued by the package itself; `webhooks:prune` is scheduled
            // by the application (routes/console.php) like the other purges.
            $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
                if ((bool) config('webhooks.enabled', true)) {
                    $schedule->command('webhooks:sweep')->everyTenMinutes()->withoutOverlapping();
                }
            });
        }

        Gate::define(self::ABILITY, static function (Authenticatable $user): bool {
            $roles = array_values((array) config('webhooks.admin_roles', ['admin']));

            return $roles !== [] && method_exists($user, 'hasAnyRole') && (bool) $user->hasAnyRole($roles);
        });

        if ((bool) config('webhooks.enabled', true) && (bool) config('webhooks.routes.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/webhooks.php');
        }
    }
}
