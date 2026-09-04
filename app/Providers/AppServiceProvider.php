<?php

namespace App\Providers;

use App\Console\Commands\SetupStorageDirectories;
use App\Models\JobStatus as AppJobStatus;
use App\Observers\JobStatusObserver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Imtigger\LaravelJobStatus\JobStatus as ImtiggerJobStatus;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Configuration de visibilité et URL pour chaque disque
     * Par défaut, tous les disques ont visibility=private et url=false
     * Vous pouvez surcharger pour certains disques spécifiques
     */
    private const DISK_CONFIG_OVERRIDES = [];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Configurer les disques de stockage AVANT le boot
        // pour que Spatie Media Library puisse les utiliser
        $this->configureStorageDisks();

        if ($this->app->environment('local') && class_exists(\Laravel\Telescope\TelescopeServiceProvider::class)) {
            $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);
            $this->app->register(TelescopeServiceProvider::class);
        }
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Register the JobStatus observer on BOTH the imtigger parent class
        // and the App\Models\JobStatus subclass. Eloquent model events fire
        // against the concrete class the instance was queried with — registering
        // only on the parent would miss updates made via `App\Models\JobStatus::find()`
        // (e.g. intermediate touch() calls from a job updating another job's row).
        //
        // Manual registration is required because (a) the `$observers` convention
        // on EventServiceProvider is a Laravel 9/10 shortcut dropped in 11/12,
        // and (b) the vendor class can't carry an `#[ObservedBy]` attribute.
        ImtiggerJobStatus::observe(JobStatusObserver::class);
        AppJobStatus::observe(JobStatusObserver::class);

        $this->configureRateLimiting();
    }

    /**
     * Global API rate limit. The framework default (60/min) was too tight for the
     * dashboard, which fires a burst of parallel requests on first render
     * (settings, menus, notifications, stats, lists) and tripped 429s in
     * production. Keyed by user id when authenticated, by IP otherwise.
     */
    private function configureRateLimiting(): void
    {
        // Applied to every /api route through `$middleware->throttleApi()` in
        // bootstrap/app.php. Defining the limiter alone does nothing.
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute((int) config('app.api_rate_limit', 120))
                ->by($request->user()?->id ?: $request->ip());
        });

        // Credential-guessing surfaces: keyed by the submitted email AND the IP so
        // one address cannot spray many accounts and one account cannot be locked
        // out from many addresses beyond the per-IP budget.
        $byEmailAndIp = fn (Request $request) => strtolower((string) $request->input('email')).'|'.$request->ip();

        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by($byEmailAndIp($request)),
            Limit::perMinute(30)->by($request->ip()),
        ]);

        RateLimiter::for('password-reset', fn (Request $request) => [
            Limit::perMinute(3)->by($byEmailAndIp($request)),
            Limit::perMinute(15)->by($request->ip()),
        ]);

        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(10)->by($request->ip()));

        // OTP codes are 5 digits with a 3-attempt cap per code; the limiter caps
        // the number of codes an address can request/verify per minute.
        RateLimiter::for('otp', fn (Request $request) => [
            Limit::perMinute(5)->by(($request->user()?->id ?: 'guest').'|'.$request->ip()),
            Limit::perMinute(20)->by($request->ip()),
        ]);

        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip()));
    }

    /**
     * Configure les disques de stockage dynamiquement
     * Les répertoires sont récupérés depuis SetupStorageDirectories
     * Les modules sont détectés automatiquement depuis database/seeders/lang/
     */
    private function configureStorageDisks(): void
    {
        // Récupérer les disques de base depuis SetupStorageDirectories
        $directories = SetupStorageDirectories::getRootDirectories();

        // Ajouter les disques des modules dynamiquement
        $modulesPath = database_path('seeders/lang');
        if (File::exists($modulesPath)) {
            $moduleFiles = File::files($modulesPath);
            foreach ($moduleFiles as $file) {
                if ($file->getExtension() === 'json') {
                    $moduleName = $file->getFilenameWithoutExtension();
                    // Ajouter le module seulement s'il n'existe pas déjà dans les directories
                    if (! in_array($moduleName, $directories)) {
                        array_push($directories, $moduleName);
                    }
                }
            }
        }

        // Configurer tous les disques (base + modules)
        foreach ($directories as $diskName) {
            // Par défaut: modules = public dans storage/app/public, système = private dans storage/app
            $isSystemDisk = in_array($diskName, [
                'profils',
                'temporaryDirectory',
                'apps',
                'chats',
                'documents',
                'chat_attachments',
                'inscriptions',
                'proof',
            ]);
            $defaultConfig = $isSystemDisk
                ? ['visibility' => 'private', 'url' => false]
                : ['visibility' => 'public', 'url' => true];

            $config = self::DISK_CONFIG_OVERRIDES[$diskName] ?? $defaultConfig;

            // Modules publics: storage/app/public/{diskName}
            // Disques système: storage/app/{diskName}
            $root = $isSystemDisk
                ? storage_path("app/private/{$diskName}")
                : storage_path("app/public/{$diskName}");

            // Pour les modules (non système), supprimer l'ancien répertoire storage/app/{diskName} s'il existe
            if (! $isSystemDisk) {
                $oldPath = storage_path("app/{$diskName}");
                if (File::exists($oldPath) && File::isDirectory($oldPath)) {
                    \Log::warning("Ancien répertoire détecté et supprimé: {$oldPath}. Les fichiers doivent être dans storage/app/public/{$diskName}");
                    File::deleteDirectory($oldPath);
                }
            }

            Config::set("filesystems.disks.{$diskName}", [
                'driver' => 'local',
                'root' => $root,
                'url' => $config['url'] ? rtrim(config('app.url'), '/')."/storage/{$diskName}" : null,
                'visibility' => $config['visibility'],
                'throw' => false,
                'report' => false,
            ]);
        }
    }
}
