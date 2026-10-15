<?php

use App\Providers\AppServiceProvider;
use App\Providers\AuthServiceProvider;
use App\Providers\BroadcastServiceProvider;
use App\Providers\EventServiceProvider;
use App\Providers\TelescopeServiceProvider;
use Imtigger\LaravelJobStatus\LaravelJobStatusBusServiceProvider;
use SupabaseLaravel\Rls\RlsServiceProvider;

return [
    AppServiceProvider::class,
    AuthServiceProvider::class,
    BroadcastServiceProvider::class,
    EventServiceProvider::class,
    TelescopeServiceProvider::class,
    LaravelJobStatusBusServiceProvider::class,
    RlsServiceProvider::class,
];
