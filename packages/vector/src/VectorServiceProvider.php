<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Support\ServiceProvider;
use SupabaseLaravel\Rest\Contracts\QueryEmbedder;
use SupabaseLaravel\Vector\Console\SyncEmbeddingsCommand;
use SupabaseLaravel\Vector\Contracts\EmbeddingProvider;
use SupabaseLaravel\Vector\Embeddings\EmbeddingManager;
use SupabaseLaravel\Vector\Indexing\EmbeddedTableRegistry;
use SupabaseLaravel\Vector\Listeners\DispatchEmbeddingRefresh;
use SupabaseLaravel\Vector\Rest\QueryTextEmbedder;
use SupabaseLaravel\Vector\Schema\BlueprintMacros;
use SupabaseLaravel\Vector\Schema\VectorSchema;

class VectorServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/vector.php', 'vector');

        $this->app->singleton(VectorSchema::class);
        $this->app->singleton(EmbeddedTableRegistry::class);
        $this->app->singleton(EmbeddingManager::class);
        $this->app->alias(EmbeddingManager::class, 'vector.embeddings');
        $this->app->bindIf(EmbeddingProvider::class, EmbeddingManager::class);

        // Contract of the rest package: embeds `query_text` of rpc/match_{table}.
        if (interface_exists(QueryEmbedder::class)) {
            $this->app->bindIf(QueryEmbedder::class, QueryTextEmbedder::class);
        }
    }

    public function boot(Dispatcher $events): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        BlueprintMacros::register();

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/vector.php' => config_path('vector.php')], 'vector-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'vector-migrations');
            $this->commands([SyncEmbeddingsCommand::class]);
        }

        if ((bool) config('vector.routes.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/vector.php');
            $this->registerCors();
        }

        $events->listen(DispatchEmbeddingRefresh::CREATED.' *', DispatchEmbeddingRefresh::class);
        $events->listen(DispatchEmbeddingRefresh::UPDATED.' *', DispatchEmbeddingRefresh::class);
    }

    /**
     * Cross-origin SPA (Angular dev server): the admin endpoints join the
     * CORS paths, as the realtime and storage packages do for their own.
     */
    private function registerCors(): void
    {
        $paths = (array) config('cors.paths', []);
        $vectorPath = trim((string) config('vector.routes.prefix', 'vector/v1'), '/').'/*';

        if (! in_array($vectorPath, $paths, true) && ! in_array('vector/*', $paths, true)) {
            config(['cors.paths' => array_merge($paths, [$vectorPath])]);
        }
    }
}
