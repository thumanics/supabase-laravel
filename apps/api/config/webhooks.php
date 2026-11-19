<?php

/*
 * Published config of packages/webhooks (the package README documents every
 * key). The admin routes sit behind the same gates as the rest of the
 * administration API (routes/api.php) plus the `manage-webhooks` Gate.
 */
return [
    'enabled' => env('WEBHOOKS_ENABLED', true),

    'tables' => [
        'webhooks' => 'webhooks',
        'deliveries' => 'webhook_deliveries',
    ],

    'admin_roles' => ['admin'],

    'url' => [
        'require_https' => env('WEBHOOKS_REQUIRE_HTTPS', env('APP_ENV', 'production') !== 'local'),
        'allow_private' => env('WEBHOOKS_ALLOW_PRIVATE_URLS', in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),
        'resolve_dns' => env('WEBHOOKS_RESOLVE_DNS', ! in_array(env('APP_ENV', 'production'), ['local', 'testing'], true)),
    ],

    'signature' => [
        'header' => 'X-Webhook-Signature',
        'tolerance' => 300,
    ],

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

    'routes' => [
        'enabled' => true,
        'prefix' => 'api/webhooks',
        'middleware' => ['api', 'feature:webhooks', 'auth:sanctum', 'user.is.blocked', 'verified', 'otp.verified', 'language'],
    ],
];
