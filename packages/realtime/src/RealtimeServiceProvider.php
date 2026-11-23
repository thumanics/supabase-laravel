<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use SupabaseLaravel\Realtime\Authorization\AuthenticatedRoomAuthorizer;
use SupabaseLaravel\Realtime\Authorization\ChannelTopicAuthorizer;
use SupabaseLaravel\Realtime\Authorization\RlsTableAccess;
use SupabaseLaravel\Realtime\Authorization\RlsVisibility;
use SupabaseLaravel\Realtime\Broadcasting\ChangeDispatcher;
use SupabaseLaravel\Realtime\Broadcasting\NullConnectionTerminator;
use SupabaseLaravel\Realtime\Broadcasting\PayloadBuilder;
use SupabaseLaravel\Realtime\Broadcasting\PusherConnectionTerminator;
use SupabaseLaravel\Realtime\Broadcasts\BroadcastStore;
use SupabaseLaravel\Realtime\Console\ListenCommand;
use SupabaseLaravel\Realtime\Console\PruneBroadcastsCommand;
use SupabaseLaravel\Realtime\Console\SyncPublicationsCommand;
use SupabaseLaravel\Realtime\Contracts\ConnectionTerminator;
use SupabaseLaravel\Realtime\Contracts\RoomAuthorizer;
use SupabaseLaravel\Realtime\Contracts\TableAccessAuthorizer;
use SupabaseLaravel\Realtime\Contracts\TopicAuthorizer;
use SupabaseLaravel\Realtime\Contracts\Visibility;
use SupabaseLaravel\Realtime\Listener\NotificationListener;
use SupabaseLaravel\Realtime\Outbox\OutboxRepository;
use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Realtime\Publications\StoredPublications;
use SupabaseLaravel\Realtime\Schema\BroadcastSchema;
use SupabaseLaravel\Realtime\Schema\PublicationSchema;
use SupabaseLaravel\Realtime\Subscriptions\SubscriptionStore;

class RealtimeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/realtime.php', 'realtime');

        $this->app->singleton(StoredPublications::class);
        $this->app->singleton(PublicationRegistry::class);
        $this->app->singleton(PublicationSchema::class);
        $this->app->singleton(OutboxRepository::class);
        $this->app->singleton(BroadcastSchema::class);
        $this->app->singleton(BroadcastStore::class);
        $this->app->singleton(SubscriptionStore::class);
        $this->app->singleton(PayloadBuilder::class);
        $this->app->singleton(ChangeDispatcher::class);
        $this->app->singleton(NotificationListener::class);
        $this->app->singleton(RealtimeManager::class);
        $this->app->alias(RealtimeManager::class, 'realtime');

        $this->app->bindIf(Visibility::class, RlsVisibility::class);

        $this->app->bindIf(ConnectionTerminator::class, function (Application $app): ConnectionTerminator {
            $connection = $app->make(Repository::class)->get('realtime.terminate.connection');

            return is_string($connection) && $connection !== ''
                ? $app->make(PusherConnectionTerminator::class)
                : new NullConnectionTerminator;
        });

        $this->app->bindIf(TableAccessAuthorizer::class, function (Application $app): TableAccessAuthorizer {
            /** @var class-string<TableAccessAuthorizer> $class */
            $class = $app->make(Repository::class)->get('realtime.table_access', RlsTableAccess::class);

            return $app->make($class);
        });

        $this->app->bindIf(TopicAuthorizer::class, function (Application $app): TopicAuthorizer {
            /** @var class-string<TopicAuthorizer> $class */
            $class = $app->make(Repository::class)->get('realtime.broadcast.replay.authorizer') ?: ChannelTopicAuthorizer::class;

            return $app->make($class);
        });

        $this->app->bindIf(RoomAuthorizer::class, function (Application $app): RoomAuthorizer {
            /** @var class-string<RoomAuthorizer> $class */
            $class = $app->make(Repository::class)->get('realtime.rooms.authorizer', AuthenticatedRoomAuthorizer::class);

            return $app->make($class);
        });
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/realtime.php' => config_path('realtime.php')], 'realtime-config');
            $this->publishes([__DIR__.'/../database/migrations' => database_path('migrations')], 'realtime-migrations');
            $this->commands([ListenCommand::class, SyncPublicationsCommand::class, PruneBroadcastsCommand::class]);
        }

        if (! (bool) config('realtime.enabled', true)) {
            return;
        }

        static::registerChannels();

        if ((bool) config('realtime.routes.enabled', true)) {
            $this->loadRoutesFrom(__DIR__.'/../routes/realtime.php');
            $this->registerCors();
        }
    }

    /**
     * Cross-origin SPA (Angular dev server): the relay endpoint joins the
     * CORS paths, as the storage package does for its own.
     */
    private function registerCors(): void
    {
        $paths = (array) config('cors.paths', []);
        $realtimePath = trim((string) config('realtime.routes.prefix', 'realtime/v1'), '/').'/*';

        if (! in_array($realtimePath, $paths, true) && ! in_array('realtime/*', $paths, true)) {
            config(['cors.paths' => array_merge($paths, [$realtimePath])]);
        }
    }

    /**
     * Channel authorisations. Laravel keeps them on the broadcaster
     * instance, so a test that swaps the broadcaster calls this again.
     */
    public static function registerChannels(): void
    {
        require __DIR__.'/../routes/channels.php';
    }
}
