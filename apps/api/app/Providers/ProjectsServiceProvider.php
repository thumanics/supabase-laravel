<?php

declare(strict_types=1);

namespace App\Providers;

use App\Platform\Provisioning\ArtisanProjectMigrator;
use App\Platform\Provisioning\DatabaseProvisioner;
use App\Platform\Provisioning\PostgresDatabaseProvisioner;
use App\Platform\Provisioning\ProjectMigrator;
use App\Projects\Auth\ProjectKeyManager;
use App\Projects\ConsoleProject;
use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use App\Projects\ProjectResolver;
use App\Projects\ProjectSecrets;
use App\Projects\Queue\ProjectJobContext;
use App\Projects\Scheduling\ProjectEventMutex;
use App\Projects\Scheduling\ProjectSchedulingMutex;
use Illuminate\Console\Scheduling\EventMutex;
use Illuminate\Console\Scheduling\SchedulingMutex;
use Illuminate\Queue\Events\JobAttempted;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Queue;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use SupabaseLaravel\Auth\Services\KeyManager;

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
        $this->app->singleton(ProjectJobContext::class);
        $this->app->singleton(ProjectSecrets::class);

        // Scheduler locks named per project. Outside a project (and always in
        // single mode) they are the framework's cache locks, name for name.
        $this->app->bind(EventMutex::class, ProjectEventMutex::class);
        $this->app->bind(SchedulingMutex::class, ProjectSchedulingMutex::class);

        $this->app->bind(DatabaseProvisioner::class, PostgresDatabaseProvisioner::class);
        $this->app->bind(ProjectMigrator::class, ArtisanProjectMigrator::class);

        // Registered here, not in boot(): every provider is registered before
        // any is booted, so entering the project of a job comes before the
        // listeners the other providers add when they boot (the job history
        // of EventServiceProvider, which also calls it first by itself).
        Event::listen(JobProcessing::class, fn (JobProcessing $event) => $this->app->make(ProjectJobContext::class)->processing($event));
    }

    public function boot(): void
    {
        // Signing keys of the project being served. Decided at each call: in
        // single mode, and for a project without a keyring of its own, these
        // are the keys of the database, as before. Bound here,
        // once every provider is registered: the binding of the package is replaced.
        $this->app->singleton(KeyManager::class, ProjectKeyManager::class);

        // The hook is static on the queue: it reads the application of the moment.
        Queue::createPayloadUsing(static fn (?string $connection, ?string $queue, array $payload): array => app()->bound(ProjectJobContext::class)
            ? app(ProjectJobContext::class)->payload($payload)
            : []);

        Event::listen(JobAttempted::class, fn (JobAttempted $event) => $this->app->make(ProjectJobContext::class)->attempted($event));

        // A console process started for one project (PROJECT_REF): entered
        // once everything is booted, before the command and its schedule load.
        if ($this->app->runningInConsole() && config('projects.mode') === 'registry') {
            $ref = ConsoleProject::fromEnvironment();

            if ($ref !== null) {
                $this->app->booted(fn () => $this->app->make(ConsoleProject::class)->enter($ref));
            }
        }
    }
}
