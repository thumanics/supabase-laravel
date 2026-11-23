<?php

use Illuminate\Support\Str;
use SupabaseLaravel\Realtime\Broadcasting\ChangeDispatcher;
use SupabaseLaravel\Realtime\Broadcasting\PayloadBuilder;
use SupabaseLaravel\Realtime\Publications\PublicationRegistry;
use SupabaseLaravel\Webhooks\Delivery\ChangeWebhookConsumer;

/*
|--------------------------------------------------------------------------
| Hosting several isolated projects on one installation
|--------------------------------------------------------------------------
|
| See docs/conception-multi-projets.md. Steps 1 to 4 of the delivery plan
| only: the current installation stays the one and only project.
|
*/
return [

    /*
    | single   (default) the installation is the only project. Nothing reads
    |          the platform registry, no connection is opened for it, and
    |          ProjectContext never touches the configuration.
    | registry the host of the request selects the project in the registry
    |          (connection `platform`): see App\Http\Middleware\ResolveProject.
    | Going back to `single` is the rollback.
    */
    'mode' => env('PROJECTS_MODE', 'single'),

    /*
    | Host of the platform console (registry mode). Requests for this host
    | belong to no project. The X-Project-Ref header is NOT honoured yet
    | (it needs an authenticated platform administrator, which is not in
    | place before step 10): a request that sends it is refused.
    */
    'console_host' => env('PROJECTS_CONSOLE_HOST'),

    /* Paths the console host serves (Request::is patterns); anything else is 404 there. */
    'console_paths' => ['up', 'platform/v1/*'],

    /* Requests per minute and per key of the platform management API. */
    'api_rate_limit' => (int) env('PROJECTS_API_RATE_LIMIT', 60),

    /* Failed key checks per minute and per address before 429 (valid keys are never counted). */
    'api_failure_limit' => (int) env('PROJECTS_API_FAILURE_LIMIT', 30),

    /*
    | The registry (connection `platform`) must live in a database of its own:
    | in the database of project 1, its administrators could read it with the
    | SQL editor (and forge a platform key with SQL writes on). Registry mode,
    | platform:install and platform:key:create refuse a shared database unless
    | this is true (the test suite only).
    */
    'allow_shared_registry' => (bool) env('PROJECTS_ALLOW_SHARED_REGISTRY', false),

    /* Seconds a host -> project resolution is kept in the cache. */
    'host_cache_ttl' => (int) env('PROJECTS_HOST_CACHE_TTL', 60),

    /*
    | Directory the local disks of the project live under. A project whose
    | storage root differs gets every local disk rooted under it moved there.
    */
    'storage_base_root' => env('PROJECTS_STORAGE_BASE_ROOT') ?: storage_path('app'),

    /*
    | Cache stores whose key prefix follows the project (the default store,
    | the store of the sessions and the one of the rate limiters are always
    | added). A store without a settable prefix (array, file) is shared.
    */
    'cache_stores' => array_values(array_filter(array_map('trim', explode(',', (string) env('PROJECTS_CACHE_STORES', ''))))),

    /*
    | Services that cache what they read from the database of a project:
    | class => method that forgets it. Only the instances already built are
    | touched (nothing is resolved just to be flushed). Singletons that other
    | singletons hold on to cannot be made `scoped`: they are flushed here.
    */
    'flush' => [
        PublicationRegistry::class => 'flush',
        PayloadBuilder::class => 'flush',
        ChangeDispatcher::class => 'flush',
        ChangeWebhookConsumer::class => 'flush',
    ],

    /* Pattern of the reference of a project: also its sub-domain. */
    'ref_pattern' => '/^[a-z0-9]{20}$/',

    'fallback_name' => Str::of((string) env('APP_NAME', 'Laravel'))->limit(100, '')->toString(),
];
