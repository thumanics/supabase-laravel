<?php

declare(strict_types=1);

namespace App\Providers;

use App\Http\Middleware\ApplyPlatformSettings;
use App\Services\Studio\PlatformFeatures;
use App\Services\Studio\PlatformSettings;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;

/**
 * Studio > Configuration: the platform settings stored by an administrator
 * (platform_settings) override the config. HTTP: the `api` group applies
 * them on every request (ApplyPlatformSettings); the settings read once at
 * boot (routes) are applied before the providers boot. Console (scheduler,
 * queue workers): everything is applied once, before the providers boot and
 * before routes/console.php reads the backup times.
 */
class PlatformSettingsServiceProvider extends ServiceProvider
{
    /**
     * Commands that write the config to disk: a cached config must never hold
     * the values of the database, nor a decrypted secret.
     *
     * @var list<string>
     */
    private const SKIPPED_COMMANDS = ['config:cache', 'optimize', 'config:clear', 'optimize:clear', 'package:discover', 'key:generate'];

    public function register(): void
    {
        $this->app->singleton(PlatformSettings::class);
        $this->app->singleton(PlatformFeatures::class);

        $this->app->booting(function (): void {
            $this->applyAtBoot();
        });
    }

    public function boot(Router $router): void
    {
        $router->prependMiddlewareToGroup('api', ApplyPlatformSettings::class);
    }

    /**
     * Applies the stored settings at boot: all of them in a console process,
     * those read once at boot in a web request. Does nothing in the tests
     * (they call apply() themselves) nor for the commands that cache the config.
     */
    public function applyAtBoot(): void
    {
        if ($this->app->runningUnitTests()) {
            return;
        }

        $console = $this->app->runningInConsole();

        if ($console && in_array((string) ($_SERVER['argv'][1] ?? ''), self::SKIPPED_COMMANDS, true)) {
            return;
        }

        $this->app->make(PlatformSettings::class)->apply(restartOnly: ! $console);
    }
}
