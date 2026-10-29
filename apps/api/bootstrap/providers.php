<?php

use App\Providers\AppServiceProvider;
use App\Providers\AuthServiceProvider;
use App\Providers\BroadcastServiceProvider;
use App\Providers\EventServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\TelescopeServiceProvider;
use Imtigger\LaravelJobStatus\LaravelJobStatusBusServiceProvider;
use SupabaseLaravel\Auth\AuthServiceProvider as SupabaseAuthServiceProvider;
use SupabaseLaravel\Cron\CronServiceProvider;
use SupabaseLaravel\Realtime\RealtimeServiceProvider;
use SupabaseLaravel\Rls\RlsServiceProvider;
use SupabaseLaravel\Storage\StorageServiceProvider;

return [
    AppServiceProvider::class,
    AuthServiceProvider::class,
    BroadcastServiceProvider::class,
    EventServiceProvider::class,
    HorizonServiceProvider::class,
    TelescopeServiceProvider::class,
    LaravelJobStatusBusServiceProvider::class,
    RlsServiceProvider::class,
    RealtimeServiceProvider::class,
    StorageServiceProvider::class,
    SupabaseAuthServiceProvider::class,
    CronServiceProvider::class,
];
