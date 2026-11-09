<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;
use SupabaseLaravel\Cron\Authorization\RoleAdminResolver;
use SupabaseLaravel\Cron\Console\PruneRunsCommand;
use SupabaseLaravel\Cron\Contracts\AdminResolver;
use SupabaseLaravel\Cron\Scheduling\ScheduleRegistrar;
use SupabaseLaravel\Cron\Support\AllowList;

class CronServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/cron.php', 'cron');

        $this->app->singleton(AllowList::class);
        $this->app->singleton(ScheduleRegistrar::class);
        $this->app->bindIf(AdminResolver::class, RoleAdminResolver::class);
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/cron.php' => config_path('cron.php')], 'cron-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'cron-migrations');
            $this->commands([PruneRunsCommand::class]);

            /*
             * The scheduler is a singleton built by `schedule:run`, `schedule:list`,
             * `schedule:work`...: the table is read when it is resolved, so a change
             * made through the API is in force at the next tick.
             */
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                $this->app->make(ScheduleRegistrar::class)->register($schedule);
            });
        }

        if ((bool) config('cron.enabled', true) && (bool) config('cron.routes.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/cron.php');
        }
    }
}
