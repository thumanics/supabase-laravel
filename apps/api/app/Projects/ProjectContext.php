<?php

declare(strict_types=1);

namespace App\Projects;

use App\Services\Studio\PlatformFeatures;
use App\Services\Studio\PlatformSettings;
use Closure;
use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Foundation\Application;
use Spatie\Permission\PermissionRegistrar;
use Throwable;

/**
 * The project the process is serving, and the way to switch.
 *
 * run() / enter() point the process at a project: the connections (pgsql,
 * pgsql_read, pgsql_log are rewritten in place, so every piece of code that
 * names them follows), the key prefix of the cache stores (hence sessions and
 * rate limiters), the root of the local disks, the CORS origins, the Sanctum
 * stateful domains, the token issuer, the settings stored in the project
 * (but the ones reserved to the installation, PlatformSettings::RESERVED) and
 * the per-process caches that hold what was read from its database. run() /
 * leave() put everything back, also when the callback throws.
 *
 * In single mode (PROJECTS_MODE, the default) nothing of that happens: the
 * current project is the one the configuration describes and the
 * configuration is never touched, no connection is purged or opened.
 *
 * A switch must not happen inside a database transaction: a connection whose
 * target changes is purged.
 */
class ProjectContext
{
    /** @var list<array{project: Project, config: array<string, mixed>|null, settings?: array<string, mixed>, purge: list<string>, disks: list<string>}> */
    private array $frames = [];

    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
    ) {}

    public function mode(): string
    {
        return $this->config->get('projects.mode') === 'registry' ? 'registry' : 'single';
    }

    public function isRegistry(): bool
    {
        return $this->mode() === 'registry';
    }

    /**
     * The installation itself: the project the configuration describes (when a
     * switch is under way, the configuration before the first one).
     */
    public function base(): Project
    {
        $first = $this->frames[0]['config'] ?? null;

        return $first !== null ? Project::fromConfigArray($first) : Project::fromConfig($this->config);
    }

    /**
     * Is the project the installation itself (the one `platform:install`
     * registered)? What it signed before the registry existed stays valid.
     */
    public function isInstallation(Project $project): bool
    {
        return $project->ref === $this->base()->ref;
    }

    public function current(): Project
    {
        $frame = end($this->frames);

        return $frame !== false ? $frame['project'] : $this->base();
    }

    public function depth(): int
    {
        return count($this->frames);
    }

    /**
     * Runs the callback inside the project, then restores the previous state
     * (also when it throws).
     *
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function run(Project $project, Closure $callback): mixed
    {
        $this->enter($project);

        try {
            return $callback();
        } finally {
            $this->leave();
        }
    }

    /**
     * Points the process at the project until leave().
     */
    public function enter(Project $project): void
    {
        if (! $this->isRegistry()) {
            $this->frames[] = ['project' => $project, 'config' => null, 'purge' => [], 'disks' => []];

            return;
        }

        $frame = [
            'project' => $project,
            'config' => $this->config->all(),
            'settings' => $this->app->make(PlatformSettings::class)->originals(),
            'purge' => [],
            'disks' => [],
        ];
        $this->frames[] = $frame;
        $index = array_key_last($this->frames);

        try {
            $this->frames[$index]['purge'] = $this->applyDatabase($project);
            // Without a prefix of its own a project never shares the base
            // installation's cache: the prefix is derived from its ref.
            $this->applyCachePrefix($project->cachePrefix ?? (string) data_get($frame['config'], 'cache.prefix', '').'p_'.$project->ref.'_');
            $this->frames[$index]['disks'] = $this->applyStorage($project);
            $this->applyHttp($project);
            $this->applyRealtime($project);
            $this->resetProcessState();
            $this->applyLimits($project);
            $this->reserveSettings($project);

            try {
                $this->applySettings();
            } finally {
                $this->cutForbiddenFeatures($project);
            }
        } catch (Throwable $e) {
            $this->leave();

            throw $e;
        }
    }

    /**
     * Undoes the last enter(): the configuration comes back exactly as it was
     * (keys added meanwhile removed), with the state of the settings service,
     * so the settings of the project that becomes current again need no new
     * read.
     */
    public function leave(): void
    {
        $frame = array_pop($this->frames);

        if ($frame === null || $frame['config'] === null) {
            return;
        }

        foreach (array_keys($this->config->all()) as $key) {
            if (! array_key_exists($key, $frame['config'])) {
                $this->config->offsetUnset($key);
            }
        }

        foreach ($frame['config'] as $key => $value) {
            $this->config->set($key, $value);
        }

        $this->app->make(PlatformSettings::class)->restoreOriginals($frame['settings'] ?? []);

        $this->applyCachePrefix((string) ($frame['config']['cache']['prefix'] ?? ''));

        foreach ($frame['purge'] as $name) {
            $this->app->make('db')->purge($name);
        }

        if ($frame['disks'] !== []) {
            $this->app->make(FilesystemManager::class)->forgetDisk($frame['disks']);
        }

        $this->resetProcessState();
    }

    /**
     * Connections of the project. Returns the names whose target changed
     * (purged now, and again when the switch is undone).
     *
     * @return list<string>
     */
    private function applyDatabase(Project $project): array
    {
        $default = (string) $this->config->get('database.default');
        $names = array_values(array_unique(array_filter(
            [$default, 'pgsql', 'pgsql_read', 'pgsql_log'],
            fn (string $name): bool => is_array($this->config->get("database.connections.{$name}"))
                && $this->config->get("database.connections.{$name}.driver") === 'pgsql',
        )));

        $changed = [];

        foreach ($names as $name) {
            $before = (array) $this->config->get("database.connections.{$name}");
            $reader = $name === 'pgsql_read';

            $after = array_merge($before, [
                'url' => null,
                'host' => $reader ? ($project->dbReadHost ?? $project->dbHost) : $project->dbHost,
                'port' => $project->dbPort,
                'database' => $project->dbName,
                'username' => $project->dbUsername,
                'password' => $project->dbPassword ?? '',
            ]);

            if ($after === $before) {
                continue;
            }

            $this->config->set("database.connections.{$name}", $after);
            $this->app->make('db')->purge($name);
            $changed[] = $name;
        }

        return $changed;
    }

    /**
     * Key prefix of the stores that can take one (the others are shared).
     */
    private function applyCachePrefix(string $prefix): void
    {
        $this->config->set('cache.prefix', $prefix);

        $names = array_merge(
            [$this->config->get('cache.default'), $this->config->get('session.store'), $this->config->get('cache.limiter')],
            (array) $this->config->get('projects.cache_stores', []),
        );

        foreach (array_unique(array_filter($names, 'is_string')) as $name) {
            if ($this->config->get("cache.stores.{$name}") === null) {
                continue;
            }

            try {
                $store = $this->app->make('cache')->store($name)->getStore();

                if (method_exists($store, 'setPrefix')) {
                    $store->setPrefix($prefix);
                }
            } catch (Throwable) {
                // A store that cannot be built here is not used by this process.
            }
        }
    }

    /**
     * @return list<string> disks whose root moved
     */
    private function applyStorage(Project $project): array
    {
        $base = rtrim((string) $this->config->get('projects.storage_base_root'), '/\\');
        // Same for files: without a root of its own a project gets
        // <base>/projects/<ref>, never the base installation's directories.
        $root = $project->storageRoot !== null
            ? rtrim($project->storageRoot, '/\\')
            : ($base === '' ? null : $base.DIRECTORY_SEPARATOR.'projects'.DIRECTORY_SEPARATOR.$project->ref);

        $moved = [];

        // Whatever its directories, a project other than the installation
        // has its own prefix on the object stores (S3, MinIO: one bucket for
        // all) and its own key and claim for the signed URLs
        // (packages/storage UrlSigner).
        if (! $this->isInstallation($project)) {
            foreach ((array) $this->config->get('filesystems.disks', []) as $name => $disk) {
                if (is_array($disk) && ($disk['driver'] ?? null) === 's3') {
                    $this->config->set("filesystems.disks.{$name}.root", ltrim(trim((string) ($disk['root'] ?? ''), '/').'/'.self::objectPrefix($project), '/'));
                    $moved[] = (string) $name;
                }
            }

            $this->config->set('supabase-storage.signing_scope', $project->ref);
        }

        if ($base === '' || $root === null || $root === $base) {
            if ($moved !== []) {
                $this->app->make(FilesystemManager::class)->forgetDisk($moved);
            }

            return $moved;
        }

        foreach ((array) $this->config->get('filesystems.disks', []) as $name => $disk) {
            $current = is_array($disk) ? (string) ($disk['root'] ?? '') : '';

            if (! is_array($disk) || ($disk['driver'] ?? null) !== 'local' || ! str_starts_with($current, $base)) {
                continue;
            }

            $this->config->set("filesystems.disks.{$name}.root", $root.substr($current, strlen($base)));
            $moved[] = (string) $name;
        }

        if ($moved !== []) {
            $this->app->make(FilesystemManager::class)->forgetDisk($moved);
        }

        // Backups: the scratch directory and the files of the project only;
        // the archives follow the disks (local root or object prefix above).
        $temporary = (string) $this->config->get('backup.backup.temporary_directory', '');
        if ($temporary !== '' && str_starts_with($temporary, $base)) {
            $temporary = $root.substr($temporary, strlen($base));
            $this->config->set('backup.backup.temporary_directory', $temporary);
        }
        if (is_array($this->config->get('backup.backup.source.files.include'))) {
            $this->config->set('backup.backup.source.files.include', [$root]);
            $this->config->set('backup.backup.source.files.exclude', array_values(array_filter([
                $temporary,
                $root.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.$this->config->get('backup.backup.name'),
            ])));
        }

        return $moved;
    }

    /** Where the objects of a project live on a shared object store. */
    public static function objectPrefix(Project $project): string
    {
        return 'projects/'.$project->ref;
    }

    /**
     * CORS origins and Sanctum stateful domains are the project's own: an
     * origin that is not listed is refused, whatever the other projects allow.
     * The hosts of the project are stateful by themselves.
     */
    private function applyHttp(Project $project): void
    {
        $this->config->set('cors.allowed_origins', $project->corsOrigins);
        // Its own hosts as well: a front served on the address of the project
        // (same origin) signs in with the cookie session without anything to declare.
        $this->config->set('sanctum.stateful', array_values(array_unique([...$project->statefulDomains, ...$project->domains])));

        $installation = $this->isInstallation($project);
        $domain = $project->domains[0] ?? null;
        $issuer = $project->issuer ?? ($installation || $domain === null
            ? null
            : Project::issuerFor($domain, (string) $this->config->get('supabase-auth.jwt.issuer')));

        if ($issuer !== null) {
            $this->config->set('supabase-auth.jwt.issuer', $issuer);
        }

        // Access tokens name their project and only count there. The tokens
        // the installation issued before it was a project carry no `ref`:
        // they stay accepted there (and nowhere else) unless told otherwise.
        $this->config->set('supabase-auth.jwt.ref', $project->ref);
        $this->config->set('supabase-auth.jwt.ref_required', ! $installation || (bool) $this->config->get('projects.auth.installation_requires_ref', false));
    }

    /**
     * Realtime: a project never broadcasts on a server it shares with the
     * others (one Pusher / Soketi application: `private-user.5` would be the
     * same channel in every project). Its events go to its own Phoenix tenant
     * (App\Services\Chat\PhoenixRealtime) or nowhere.
     */
    private function applyRealtime(Project $project): void
    {
        if ($this->isInstallation($project) || (bool) $this->config->get('projects.realtime.allow_shared_broadcaster', false)) {
            return;
        }

        if (! in_array($this->config->get('broadcasting.default'), ['phoenix', 'null', 'log'], true)) {
            $this->config->set('broadcasting.default', 'null');
        }
    }

    /**
     * Forgets what the process holds on to from the database of the previous
     * project: scoped instances, per-process caches, permission cache.
     */
    private function resetProcessState(): void
    {
        $this->app->forgetScopedInstances();

        foreach ((array) $this->config->get('projects.flush', []) as $class => $method) {
            if (is_string($class) && is_string($method) && $this->app->resolved($class) && $this->app->bound($class)) {
                try {
                    $this->app->make($class)->{$method}();
                } catch (Throwable) {
                    // Nothing to forget.
                }
            }
        }

        if ($this->app->bound(PermissionRegistrar::class)) {
            try {
                $this->app->make(PermissionRegistrar::class)->forgetCachedPermissions();
            } catch (Throwable) {
                // The cache is not reachable: nothing is cached.
            }
        }
    }

    /**
     * What the platform caps for this project, where the project side reads
     * it (App\Projects\ProjectLimits, PlatformFeatures, packages/storage).
     * Plain configuration: restored with the rest when the project is left.
     */
    private function applyLimits(Project $project): void
    {
        $this->config->set('projects.current_limits', $project->limits);

        $storage = $project->limits['max_storage_bytes'] ?? null;
        $this->config->set('supabase-storage.max_total_bytes', is_int($storage) ? $storage : null);
    }

    /**
     * A hosted project never overrides the settings that say where the
     * server may connect (PlatformSettings::RESERVED): set before its
     * settings are read, and read by every later apply() of the request or
     * the job. Plain configuration: restored when the project is left.
     */
    private function reserveSettings(Project $project): void
    {
        $this->config->set('projects.reserved_settings', ! $this->isInstallation($project));
    }

    /**
     * The bricks the platform does not allow this project are cut here, from
     * the registry alone: the settings of the project (its database, its
     * cache) may be unreadable, a forbidden brick is never left running for
     * that. Runs after the settings, so nothing they hold switches it back on.
     */
    private function cutForbiddenFeatures(Project $project): void
    {
        if (is_array($project->limits['allowed_features'] ?? null)) {
            PlatformFeatures::cutForbidden($this->config);
        }
    }

    /**
     * Settings stored in the database of the project (never throws).
     */
    private function applySettings(): void
    {
        $this->app->make(PlatformSettings::class)->apply();
    }
}
