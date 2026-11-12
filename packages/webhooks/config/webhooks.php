<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Enable the package
    |--------------------------------------------------------------------------
    |
    | When false no change is turned into a delivery and the admin routes are
    | not registered. The realtime package must be enabled too: a webhook
    | listens to the same outbox (config/realtime.php `publications`).
    | https://supabase.com/docs/guides/database/webhooks
    |
    */
    'enabled' => env('WEBHOOKS_ENABLED', true),

    'tables' => [
        'webhooks' => 'webhooks',
        'deliveries' => 'webhook_deliveries',
    ],

    /*
    |--------------------------------------------------------------------------
    | Who manages webhooks
    |--------------------------------------------------------------------------
    |
    | Roles (spatie/permission) allowed on the admin routes, i.e. the Gate
    | ability `manage-webhooks`; the same roles read the tables under RLS
    | (migration add_rls_policies_to_webhook_tables, auth.has_role()).
    |
    */
    'admin_roles' => ['admin'],

    /*
    |--------------------------------------------------------------------------
    | Target URL policy (anti-SSRF)
    |--------------------------------------------------------------------------
    |
    | A webhook URL is validated when it is created or updated and checked
    | again right before every delivery (the DNS answer may have changed):
    |  - require_https : http:// is refused (default: everywhere but a local
    |                    environment);
    |  - allow_private : loopback, link-local (169.254.x, the cloud metadata
    |                    address), private (10/8, 172.16/12, 192.168/16,
    |                    fc00::/7), CGNAT and `localhost`/`.local`/`.internal`
    |                    hosts are refused (default: allowed in `local` and
    |                    `testing` only; staging and any other environment
    |                    refuse them);
    |  - resolve_dns   : the host is resolved and every answer must pass the
    |                    same check (default: everywhere but local/testing).
    | Credentials in the URL (user:pass@host) are always refused.
    | https://cheatsheetseries.owasp.org/cheatsheets/Server_Side_Request_Forgery_Prevention_Cheat_Sheet.html
    |
    */
    'url' => [
        'require_https' => env('WEBHOOKS_REQUIRE_HTTPS', env('APP_ENV', 'production') !== 'local'),
        'allow_private' => env('WEBHOOKS_ALLOW_PRIVATE_URLS', in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),
        // Everywhere but local and testing: a staging environment must not
        // let a webhook reach an internal address through a public name.
        'resolve_dns' => env('WEBHOOKS_RESOLVE_DNS', ! in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Signature
    |--------------------------------------------------------------------------
    |
    | Every request carries `X-Webhook-Signature: t=<unix time>,v1=<hex>` where
    | v1 = HMAC-SHA256(secret, "<t>.<raw body>"), the scheme Stripe documents
    | (https://docs.stripe.com/webhooks#verify-manually): the timestamp is
    | signed with the body, so a captured request cannot be replayed after
    | `tolerance` seconds. Supabase sends its webhooks through pg_net without
    | a signature, custom headers only; the signature is our addition.
    |
    */
    'signature' => [
        'header' => 'X-Webhook-Signature',
        'tolerance' => 300,
    ],

    /*
    |--------------------------------------------------------------------------
    | Delivery
    |--------------------------------------------------------------------------
    |
    | Deliveries are queued jobs (`queue`). A 2xx answer is a success;
    | anything else (or a connection error) is retried after backoff[n-1]
    | seconds, n being the attempt that failed, until `max_attempts`.
    | `response_body_limit` bytes of the answer are read (streamed, the rest
    | is never downloaded) and kept in the history. Succeeded and exhausted
    | deliveries older than `retention_days` are deleted by
    | `php artisan webhooks:prune`. A row still `pending` `stale_after`
    | minutes after its `scheduled_at` (worker killed, queue entry lost) is
    | re-queued by `php artisan webhooks:sweep`, scheduled every ten minutes
    | by the package.
    |
    */
    'delivery' => [
        'queue' => env('WEBHOOKS_QUEUE', 'webhooks'),
        'connection' => env('WEBHOOKS_QUEUE_CONNECTION'),
        'timeout' => (int) env('WEBHOOKS_TIMEOUT', 10),
        'max_attempts' => (int) env('WEBHOOKS_MAX_ATTEMPTS', 5),
        'backoff' => [10, 60, 300, 1800, 7200],
        'response_body_limit' => 2000,
        'retention_days' => (int) env('WEBHOOKS_RETENTION_DAYS', 30),
        'stale_after' => (int) env('WEBHOOKS_STALE_AFTER_MINUTES', 15),
        'user_agent' => 'supabase-laravel-webhooks/1.0',
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    |
    | Admin CRUD: GET/POST {prefix}, GET/PUT/DELETE {prefix}/{id},
    | GET {prefix}/{id}/deliveries, GET {prefix}/{id}/deliveries/{delivery},
    | POST {prefix}/{id}/deliveries/{delivery}/replay. The group is guarded by
    | the `can:manage-webhooks` Gate on top of `middleware`.
    |
    */
    'routes' => [
        'enabled' => true,
        'prefix' => 'api/webhooks',
        'middleware' => ['api', 'auth:sanctum'],
    ],
];
