<?php

namespace App\Providers;

use App\Broadcasting\PhoenixBroadcaster;
use App\Console\Commands\SetupStorageDirectories;
use App\Http\Middleware\ApplyImpersonation;
use App\Models\JobStatus as AppJobStatus;
use App\Observers\JobStatusObserver;
use App\Services\Chat\ChatProfiles;
use App\Services\Chat\PhoenixChatConsumer;
use App\Services\Chat\PhoenixRealtime;
use App\Services\Impersonation\ImpersonationManager;
use App\Services\Mail\MailTemplates;
use App\Services\Mail\TemplateCatalogue;
use App\Services\Tokens\AccessTokenGuard;
use Illuminate\Auth\RequestGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Imtigger\LaravelJobStatus\JobStatus as ImtiggerJobStatus;
use Spatie\Activitylog\Models\Activity;
use SupabaseLaravel\Auth\Contracts\MailTemplateRenderer;
use SupabaseLaravel\Realtime\Broadcasting\ChangeDispatcher;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Configuration de visibilité et URL pour chaque disque
     * Par défaut, tous les disques ont visibility=private et url=false
     * Vous pouvez surcharger pour certains disques spécifiques
     */
    private const DISK_CONFIG_OVERRIDES = [];

    /**
     * Minimum length of a new password, see configurePasswordRules().
     */
    public const PASSWORD_MIN_LENGTH = 12;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Chat over the Phoenix realtime server (config chat.phoenix): the
        // changes of the messages go to the room of their channel, and are no
        // longer sent member by member over the Pusher path.
        $this->app->afterResolving(ChangeDispatcher::class, function (ChangeDispatcher $dispatcher): void {
            if ($this->app->make(PhoenixRealtime::class)->enabled()) {
                $dispatcher->addConsumer($this->app->make(PhoenixChatConsumer::class));
                config(['realtime.delivered_elsewhere' => array_values(array_unique([
                    ...(array) config('realtime.delivered_elsewhere', []),
                    PhoenixChatConsumer::TABLE,
                ]))]);
            }
        });

        // Configurer les disques de stockage AVANT le boot
        // pour que Spatie Media Library puisse les utiliser
        $this->configureStorageDisks();

        // Editable e-mail templates (Studio > Modèles d'e-mails): the package
        // e-mails (magic link, invitation) are drawn from them too.
        $this->app->singleton(TemplateCatalogue::class);
        $this->app->singleton(MailTemplates::class);
        $this->app->bind(MailTemplateRenderer::class, MailTemplates::class);

        // Chat: the names of the accounts are read once per request.
        $this->app->scoped(ChatProfiles::class);

        $this->registerAccessTokens();

        if ($this->app->environment('local') && class_exists(\Laravel\Telescope\TelescopeServiceProvider::class)) {
            $this->app->register(\Laravel\Telescope\TelescopeServiceProvider::class);
            $this->app->register(TelescopeServiceProvider::class);
        }
    }

    /**
     * Scoped personal access tokens (`Bearer sl_pat_…`): the `access-token`
     * guard joins Sanctum's guard list (first, so a session cookie sent along with a token never wins; it only answers for a token that the
     * EnforceAccessToken middleware, first of the `api` group in bootstrap/app.php,
     * validated on this request).
     */
    private function registerAccessTokens(): void
    {
        $this->app->booting(function (Application $app): void {
            $config = $app['config'];

            $config->set('auth.guards.access-token', ['driver' => 'access-token', 'provider' => $config->get('auth.defaults.provider', 'users')]);

            $guards = (array) $config->get('sanctum.guard', ['web']);
            if (! in_array('access-token', $guards, true)) {
                array_unshift($guards, 'access-token');
                $config->set('sanctum.guard', $guards);
            }
        });

        Auth::extend('access-token', function (Application $app, string $name, array $config) {
            $provider = $app[AuthFactory::class]->createUserProvider($config['provider'] ?? null);

            return tap(new RequestGuard(new AccessTokenGuard($provider), $app['request'], $provider), fn ($guard) => $app->refresh('request', $guard, 'setRequest'));
        });
    }

    /**
     * Studio > Voir en tant que: the middleware joins the `api` group once every
     * provider has booted (it must follow the session check of packages/auth),
     * and the activity logs written while an administrator views the application
     * carry his id (`impersonated_by`).
     */
    private function bootImpersonation(): void
    {
        $this->app->scoped(ImpersonationManager::class);

        $this->app->booted(function (): void {
            $this->app->make(Router::class)->pushMiddlewareToGroup('api', ApplyImpersonation::class);
        });

        Activity::creating(function (Activity $activity): void {
            $admin = $this->app->make(ImpersonationManager::class)->actingAdminId();

            if ($admin !== null && ! $activity->properties->has('impersonated_by')) {
                $activity->properties = $activity->properties->put('impersonated_by', $admin);
            }
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->bootImpersonation();

        // BROADCAST_CONNECTION=phoenix: everything the application broadcasts
        // goes to the Supabase Realtime (Phoenix) server. That server has no
        // "terminate the connections of a user": a blocked account stops
        // receiving when its token ends (ten minutes at most).
        Broadcast::extend('phoenix', fn ($app): PhoenixBroadcaster => new PhoenixBroadcaster($app->make(PhoenixRealtime::class)));

        if (config('broadcasting.default') === 'phoenix') {
            config(['realtime.terminate.connection' => null]);
        }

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
        $this->configurePasswordRules();
        $this->alignRecoveryFlowLifetime();
        $this->warnAboutUnencryptedBackups();
    }

    /**
     * The PKCE flow of a password recovery (POST /auth/v1/recover with a
     * code_challenge) lives as long as the reset link the application mails
     * (ResetPasswordService: `app.time_expiration_token` minutes): a link
     * still valid always finds its flow.
     */
    private function alignRecoveryFlowLifetime(): void
    {
        config(['supabase-auth.pkce.recovery_ttl_seconds' => max(1, (int) config('app.time_expiration_token', 180)) * 60]);
    }

    /**
     * `backup:run` in production without an archive password (BACKUP_ARCHIVE_PASSWORD,
     * or Studio > Sauvegardes) writes a zip anybody who reaches the backup disk
     * can read: the backup still runs, a warning is logged at each run. The
     * password is read when the command starts, once the Studio settings are
     * applied to the config.
     */
    private function warnAboutUnencryptedBackups(): void
    {
        Event::listen(function (CommandStarting $event): void {
            if ($event->command !== 'backup:run' || ! $this->app->isProduction()) {
                return;
            }

            if (blank(config('backup.backup.password'))) {
                Log::warning('backup:run: the archive is not encrypted (BACKUP_ARCHIVE_PASSWORD is empty).');
            }
        });
    }

    /**
     * Minimum length of every NEW password (sign-up, reset, change). Supabase
     * exposes the same knob as GOTRUE_PASSWORD_MIN_LENGTH (supabase/auth,
     * internal/conf/configuration.go); we set it to 12, which the Angular
     * validator mirrors (apps/web passwordValidators.ts). The leak check is
     * the NotPwnedPassword rule (HIBP), added next to this one.
     *
     * Logins and the "current password" field are not checked against it:
     * accounts created before this rule keep their shorter password.
     */
    private function configurePasswordRules(): void
    {
        // Read at validation time: an administrator may change the length from
        // the studio (packages/auth settings, applied to the config per request).
        Password::defaults(fn (): Password => Password::min(max(
            8,
            (int) config('supabase-auth.settings.password_min_length', self::PASSWORD_MIN_LENGTH),
        )));
    }

    /**
     * Rate limiters. `api` is attached to every /api route by throttleApi() in
     * bootstrap/app.php; the others are attached per route in routes/api.php.
     *
     * No limiter is keyed by the client IP ALONE: trusted proxies are not
     * configured, so behind a reverse proxy (Traefik/Dokploy) every client
     * shares the proxy's address and an IP-only budget becomes ONE global
     * budget (e.g. 30 failed logins anywhere locking the login page for
     * everybody, or 10 sign-ups per minute for the whole platform).
     */
    private function configureRateLimiting(): void
    {
        // Global budget per AUTHENTICATED user. 120/min absorbs the burst of
        // parallel calls the dashboard fires on first render. Anonymous calls
        // (login page bootstrap: settings, languages...) are not counted here;
        // their sensitive endpoints have dedicated limiters below. Chunk uploads
        // have their own `uploads` budget.
        // Dynamic client registration of the OAuth server (anonymous): per address.
        RateLimiter::for('oauth-register', fn (Request $request) => [
            Limit::perMinute(max(1, (int) config('oauth.registration.rate_limit', 10)))->by('oauth-register:'.$request->ip()),
            Limit::perDay(max(1, (int) config('oauth.registration.daily_limit', 50)))->by('oauth-register-day:'.$request->ip()),
        ]);

        // Platform management API: per client address, counted before the key is checked.
        RateLimiter::for('api', function (Request $request) {
            $user = $request->user();

            if ($request->is('api/files/upload-chunk')) {
                return Limit::none();
            }

            // Guests: a wide per-IP budget (the sign-in page fires a few calls
            // at once). Without one, the public endpoints that have no limiter
            // of their own (image transforms, signed downloads) were unlimited.
            if (! $user) {
                return Limit::perMinute(max(1, (int) config('app.guest_rate_limit', 300)))->by('guest|'.$request->ip());
            }

            return Limit::perMinute(max(1, (int) config('app.api_rate_limit', 120)))
                ->by('api|'.$user->getAuthIdentifier());
        });

        // Credential-guessing surfaces: keyed by the submitted email AND the IP,
        // so one account cannot be brute-forced and a shared IP never locks out
        // the other accounts.
        $byEmailAndIp = fn (Request $request): string => strtolower(trim((string) $request->input('email'))).'|'.$request->ip();

        // Two budgets: the pair (one client on one account) and the account
        // alone, whatever the IP (distributed guessing of one account). No
        // budget per IP alone: a shared address (office, campus) must not lock
        // the other accounts out (RateLimitingTest).
        RateLimiter::for('login', fn (Request $request) => [
            Limit::perMinute(5)->by('login|'.$byEmailAndIp($request)),
            Limit::perMinute(20)->by('login-email|'.strtolower(trim((string) $request->input('email')))),
        ]);

        RateLimiter::for('payments-create', fn (Request $request) => [
            Limit::perMinute(10)->by('payments-create-min|'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
            Limit::perHour(max(1, (int) config('payments.create_per_hour', 30)))->by('payments-create|'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
        ]);

        RateLimiter::for('password-reset', fn (Request $request) => Limit::perMinute(3)->by('password-reset|'.$byEmailAndIp($request)));

        RateLimiter::for('register', fn (Request $request) => Limit::perMinute(5)->by('register|'.$byEmailAndIp($request)));

        // OTP codes are 6 digits with a 3-attempt cap per code; the limiter caps
        // the number of codes one account can request/verify per minute.
        RateLimiter::for('otp', fn (Request $request) => Limit::perMinute(5)
            ->by('otp|'.($request->user()?->id ?: 'guest|'.$request->ip())));

        RateLimiter::for('uploads', fn (Request $request) => Limit::perMinute(max(1, (int) config('app.upload_rate_limit', 120)))
            ->by('uploads|'.($request->user()?->id ?: $request->ip())));

        // Chat: messages (new, edited) one account may send per minute, on
        // top of the global `api` budget.
        RateLimiter::for('chat-messages', fn (Request $request) => Limit::perMinute(max(1, (int) config('chat.messages.rate_limit', 30)))
            ->by('chat-messages|'.($request->user()?->id ?: $request->ip())));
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
