<?php

use App\Projects\ProjectSecrets;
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
| See docs/conception-multi-projets.md. Steps 1 to 11 of the delivery plan.
| In single mode the current installation stays the one and only project.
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
    | belong to no project. The X-Project-Ref header is honoured there only,
    | by the platform API, for a signed-in platform administrator; on the
    | host of a project a request that sends it is refused.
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
        ProjectSecrets::class => 'flush',
    ],

    /*
    | Queued jobs (registry mode). A job pushed inside a project carries its
    | reference and is run inside it. A job without one runs in the context
    | of the installation, unless this is true: it is then failed (the jobs of
    | the platform itself, App\Projects\Queue\PlatformJob, are never refused).
    | Recommended in production, yet false by default: the marker is read on
    | the job class, so a notification, mailable, listener or broadcast queued
    | by a command run outside any project cannot carry it and would be
    | dropped (see docs/deploiement.md).
    */
    'queue' => [
        'require_ref' => (bool) env('PROJECTS_QUEUE_REQUIRE_REF', false),
    ],

    /*
    | `projects:schedule-run`: how many projects have their scheduler run at
    | the same time, and the seconds after which the scheduler of a project
    | that is not done is stopped (the tick comes back every minute).
    */
    'schedule' => [
        'concurrency' => max(1, (int) env('PROJECTS_SCHEDULE_CONCURRENCY', 4)),
        'timeout' => max(1, (int) env('PROJECTS_SCHEDULE_TIMEOUT', 55)),
    ],

    /*
    | Provisioning (projects:create, projects:purge…). The database and the
    | login role of a project are both named <name_prefix><ref>: never chosen
    | by the caller. They are created through the connection `platform_admin`
    | (PLATFORM_ADMIN_DB_*, a role with CREATEDB and CREATEROLE).
    */
    'provisioning' => [
        'name_prefix' => env('PROJECTS_DB_PREFIX', 'p_'),
        /* Template database of a new project (empty: the cluster default). */
        'template' => env('PROJECTS_DB_TEMPLATE'),
        /* Extensions the administration role creates in a new database (the project role is not a superuser). */
        'extensions' => array_values(array_filter(array_map('trim', explode(',', (string) env('PROJECTS_DB_EXTENSIONS', ''))))),
        /* Cluster roles the project role is made a member of, when they exist (packages/rls). */
        'member_of' => array_values(array_filter(array_map('trim', explode(',', (string) env('PROJECTS_DB_MEMBER_OF', 'anon,authenticated,service_role'))))),
        /* Queue of the operations started by the management API (empty: the default one). */
        'queue' => env('PROJECTS_PROVISIONING_QUEUE'),
        /* Days between projects:delete and the purge of the database, role and files. */
        'purge_after_days' => max(0, (int) env('PROJECTS_PURGE_AFTER_DAYS', 30)),
    ],

    /*
    | Access tokens (registry mode) carry the reference of their project and
    | are refused anywhere else. The installation registered as project 1
    | still accepts its own tokens issued before (no `ref` claim) unless this
    | is true: turn it on one token lifetime after the switch.
    */
    'auth' => [
        'installation_requires_ref' => (bool) env('PROJECTS_INSTALLATION_REQUIRE_REF', false),
    ],

    /*
    | API keys of the projects (`projects:key:create`): a presented key must
    | be a live key of the project of the host. true: every request to a
    | project must present one.
    */
    'api_keys' => [
        'required' => (bool) env('PROJECTS_API_KEYS_REQUIRED', false),
    ],

    /*
    | Realtime (registry mode). A project other than the installation only
    | broadcasts to its own Phoenix tenant (`projects:realtime-tenant`); a
    | shared Pusher / Soketi application is switched off for it unless
    | `allow_shared_broadcaster`. `projects:realtime-listen` checks the list
    | of the active projects every `refresh` seconds.
    */
    'realtime' => [
        'allow_shared_broadcaster' => (bool) env('PROJECTS_REALTIME_SHARED_BROADCASTER', false),
        'refresh' => max(1, (int) env('PROJECTS_REALTIME_REFRESH', 30)),
    ],

    /*
    | Console of the platform administrators (`platform:admin:create`): their
    | sessions exist on the console host only, in a host-only cookie. Minutes:
    | life of a session, idle time that ends it, life of a login challenge,
    | how long an authentication counts as recent for the sensitive actions,
    | and how long an account stays locked after `max_attempts` failures
    | (password or authenticator code).
    */
    'console' => [
        'cookie' => env('PROJECTS_CONSOLE_COOKIE', 'sl_console'),
        'totp_issuer' => env('PROJECTS_CONSOLE_TOTP_ISSUER', env('APP_NAME', 'Laravel').' console'),
        'session_minutes' => max(1, (int) env('PROJECTS_CONSOLE_SESSION_MINUTES', 480)),
        'idle_minutes' => max(1, (int) env('PROJECTS_CONSOLE_IDLE_MINUTES', 30)),
        'challenge_minutes' => max(1, (int) env('PROJECTS_CONSOLE_CHALLENGE_MINUTES', 5)),
        'reauth_minutes' => max(1, (int) env('PROJECTS_CONSOLE_REAUTH_MINUTES', 10)),
        'max_attempts' => max(1, (int) env('PROJECTS_CONSOLE_MAX_ATTEMPTS', 5)),
        'lock_minutes' => max(1, (int) env('PROJECTS_CONSOLE_LOCK_MINUTES', 15)),
        /* Login attempts per minute and per address. */
        'login_rate_limit' => max(1, (int) env('PROJECTS_CONSOLE_LOGIN_RATE_LIMIT', 10)),
        /* Requests per minute and per console session. */
        'rate_limit' => max(1, (int) env('PROJECTS_CONSOLE_RATE_LIMIT', 300)),
    ],

    /*
    | Limits of the platform a project cannot go over: the defaults of every
    | project until the registry says otherwise (`installation_settings`, key
    | `default_limits`, then `projects.limits` of one project). Empty: no
    | limit. `current_limits` is written by ProjectContext for the project
    | being served: never set it by hand.
    */
    'limits' => [
        'defaults' => [
            'allowed_features' => env('PROJECTS_LIMIT_FEATURES') === null ? null : array_values(array_filter(array_map('trim', explode(',', (string) env('PROJECTS_LIMIT_FEATURES'))))),
            'max_storage_bytes' => env('PROJECTS_LIMIT_STORAGE_BYTES') === null ? null : (int) env('PROJECTS_LIMIT_STORAGE_BYTES'),
            'max_users' => env('PROJECTS_LIMIT_USERS') === null ? null : (int) env('PROJECTS_LIMIT_USERS'),
        ],
    ],
    'current_limits' => null,

    /*
    | Backups per project (`projects:backup`, `projects:restore`): encrypted
    | archives under <root>/projects/<ref>/backups (root: the storage base
    | root by default). `keep` newest archives are kept, none older than
    | `keep_days` days (0: no age limit). `at`: time of the daily run started
    | by `projects:schedule-run` (empty: never). `key`: secret the key of
    | each archive is derived from (the application key by default).
    */
    'backup' => [
        'root' => env('PROJECTS_BACKUP_ROOT'),
        'key' => env('PROJECTS_BACKUP_KEY'),
        'keep' => max(1, (int) env('PROJECTS_BACKUP_KEEP', 7)),
        'keep_days' => max(0, (int) env('PROJECTS_BACKUP_KEEP_DAYS', 0)),
        'at' => env('PROJECTS_BACKUP_AT', '02:30'),
        'bin_path' => env('PROJECTS_BACKUP_BIN_PATH'),
        'timeout' => max(1, (int) env('PROJECTS_BACKUP_TIMEOUT', 3600)),
    ],

    /* Daily usage of every project (`projects:collect-usage`), started by `projects:schedule-run` at this time (empty: never). */
    'usage' => [
        'at' => env('PROJECTS_USAGE_AT', '23:55'),
    ],

    /* Pattern of the reference of a project: also its sub-domain. */
    'ref_pattern' => '/^[a-z0-9]{20}$/',

    'fallback_name' => Str::of((string) env('APP_NAME', 'Laravel'))->limit(100, '')->toString(),
];
