<?php

namespace SupabaseLaravel\Storage;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use SupabaseLaravel\Storage\Authorization\DirectDatabaseContext;
use SupabaseLaravel\Storage\Authorization\PolicyAuthorizer;
use SupabaseLaravel\Storage\Authorization\RlsAuthorizer;
use SupabaseLaravel\Storage\Authorization\RoleAdminResolver;
use SupabaseLaravel\Storage\Console\PruneOrphanObjectsCommand;
use SupabaseLaravel\Storage\Console\PruneResumableUploadsCommand;
use SupabaseLaravel\Storage\Contracts\AdminResolver;
use SupabaseLaravel\Storage\Contracts\DatabaseContext;
use SupabaseLaravel\Storage\Contracts\ImageTransformer;
use SupabaseLaravel\Storage\Contracts\S3CredentialResolver;
use SupabaseLaravel\Storage\Contracts\StorageAuthorizer;
use SupabaseLaravel\Storage\Image\GdImageTransformer;
use SupabaseLaravel\Storage\Image\NullImageTransformer;
use SupabaseLaravel\Storage\Models\Bucket;
use SupabaseLaravel\Storage\Models\StorageObject;
use SupabaseLaravel\Storage\Policies\BucketPolicy;
use SupabaseLaravel\Storage\Policies\StorageObjectPolicy;
use SupabaseLaravel\Storage\S3\NullCredentialResolver;
use SupabaseLaravel\Storage\Support\MimeSniffer;
use SupabaseLaravel\Storage\Support\UrlSigner;

class StorageServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/supabase-storage.php', 'supabase-storage');

        $this->app->singletonIf(AdminResolver::class, RoleAdminResolver::class);
        $this->app->singleton(MimeSniffer::class);
        $this->app->singleton(UrlSigner::class);

        $this->app->bindIf(StorageAuthorizer::class, function (Application $app): StorageAuthorizer {
            if ((bool) config('supabase-storage.rls.enabled')) {
                $class = config('supabase-storage.rls.authorizer') ?: RlsAuthorizer::class;

                return $app->make($class);
            }

            return $app->make(PolicyAuthorizer::class);
        });

        $this->app->bindIf(DatabaseContext::class, function (Application $app): DatabaseContext {
            $class = (bool) config('supabase-storage.rls.enabled') ? config('supabase-storage.rls.context') : null;

            return $app->make(is_string($class) && $class !== '' ? $class : DirectDatabaseContext::class);
        });

        $this->app->bindIf(S3CredentialResolver::class, function (Application $app): S3CredentialResolver {
            $class = config('supabase-storage.s3.resolver');

            return is_string($class) && $class !== '' ? $app->make($class) : new NullCredentialResolver;
        });

        $this->app->bindIf(ImageTransformer::class, function (Application $app): ImageTransformer {
            $class = config('supabase-storage.image_transformation.transformer');

            if (is_string($class) && $class !== '') {
                return $app->make($class);
            }

            return extension_loaded('gd') ? new GdImageTransformer : new NullImageTransformer;
        });
    }

    public function boot(): void
    {
        $this->registerDisk();

        Gate::policy(Bucket::class, BucketPolicy::class);
        Gate::policy(StorageObject::class, StorageObjectPolicy::class);

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ((bool) config('supabase-storage.routes.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/storage.php');
            $this->registerCors();
        }

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/supabase-storage.php' => config_path('supabase-storage.php'),
            ], 'supabase-storage-config');

            $this->publishes([
                __DIR__.'/../database/migrations' => database_path('migrations'),
            ], 'supabase-storage-migrations');

            $this->commands([PruneResumableUploadsCommand::class, PruneOrphanObjectsCommand::class]);
        }
    }

    /**
     * Declare the storage disk unless the application already did.
     */
    private function registerDisk(): void
    {
        $disk = (string) config('supabase-storage.disk');

        if (! is_array(config("filesystems.disks.{$disk}"))) {
            config(["filesystems.disks.{$disk}" => (array) config('supabase-storage.disk_config')]);
        }
    }

    /**
     * Cross-origin SPA (Angular dev server): add the storage routes to the
     * CORS paths and expose the headers that clients read.
     */
    private function registerCors(): void
    {
        $paths = (array) config('cors.paths', []);
        $storagePath = trim((string) config('supabase-storage.routes.prefix'), '/').'/*';

        if (! in_array($storagePath, $paths, true) && ! in_array('storage/*', $paths, true)) {
            config(['cors.paths' => array_merge($paths, [$storagePath])]);
        }

        $exposed = (array) config('cors.exposed_headers', []);
        $storageHeaders = ['ETag', 'Content-Disposition', 'Location', 'Upload-Offset', 'Upload-Length', 'Upload-Expires', 'Tus-Resumable', 'Tus-Version', 'Tus-Extension', 'Tus-Max-Size'];

        config(['cors.exposed_headers' => array_values(array_unique(array_merge($exposed, $storageHeaders)))]);
    }
}
