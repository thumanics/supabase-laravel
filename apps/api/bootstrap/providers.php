<?php

use App\Providers\AppServiceProvider;
use App\Providers\AuthHooksServiceProvider;
use App\Providers\AuthServiceProvider;
use App\Providers\BroadcastServiceProvider;
use App\Providers\EventServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\IdentityProvidersServiceProvider;
use App\Providers\LogDrainServiceProvider;
use App\Providers\PlatformSettingsServiceProvider;
use App\Providers\ProjectsServiceProvider;
use App\Providers\TelescopeServiceProvider;
use Imtigger\LaravelJobStatus\LaravelJobStatusBusServiceProvider;
use SupabaseLaravel\Auth\AuthServiceProvider as SupabaseAuthServiceProvider;
use SupabaseLaravel\Cron\CronServiceProvider;
use SupabaseLaravel\GraphQL\GraphQLServiceProvider;
use SupabaseLaravel\Realtime\RealtimeServiceProvider;
use SupabaseLaravel\Rls\RlsServiceProvider;
use SupabaseLaravel\Storage\StorageServiceProvider;
use SupabaseLaravel\Sync\SyncServiceProvider;
use SupabaseLaravel\Vector\VectorServiceProvider;
use SupabaseLaravel\Webhooks\WebhooksServiceProvider;

return [
    AppServiceProvider::class,
    AuthHooksServiceProvider::class,
    AuthServiceProvider::class,
    BroadcastServiceProvider::class,
    EventServiceProvider::class,
    HorizonServiceProvider::class,
    IdentityProvidersServiceProvider::class,
    LogDrainServiceProvider::class,
    PlatformSettingsServiceProvider::class,
    ProjectsServiceProvider::class,
    TelescopeServiceProvider::class,
    LaravelJobStatusBusServiceProvider::class,
    RlsServiceProvider::class,
    RealtimeServiceProvider::class,
    StorageServiceProvider::class,
    SupabaseAuthServiceProvider::class,
    VectorServiceProvider::class,
    CronServiceProvider::class,
    WebhooksServiceProvider::class,
    GraphQLServiceProvider::class,
    SyncServiceProvider::class,
];
