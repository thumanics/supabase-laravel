<?php

use SupabaseLaravel\Realtime\Authorization\AuthenticatedRoomAuthorizer;
use SupabaseLaravel\Realtime\Authorization\RlsTableAccess;

/*
|--------------------------------------------------------------------------
| Realtime: database changes (outbox), presence and broadcast
|--------------------------------------------------------------------------
|
| Diffusion through Soketi (Pusher protocol, config/broadcasting.php) by
| `php artisan realtime:listen`. Defaults and every option:
| packages/realtime/config/realtime.php.
|
*/

return [

    'enabled' => env('REALTIME_ENABLED', true),

    'connection' => env('REALTIME_CONNECTION'),

    'outbox' => [
        'table' => 'realtime_outbox',
        'channel' => env('REALTIME_NOTIFY_CHANNEL', 'realtime'),
        'batch' => 200,
        'max_attempts' => 5,
        'retention_minutes' => 60 * 24,
    ],

    'listen' => [
        'interval' => (int) env('REALTIME_DRAIN_INTERVAL', 30),
    ],

    /*
    | Published tables (opt-in, none by default): add a table served by
    | /rest/v1 here, run `php artisan realtime:sync`, and keep `hidden` in
    | line with the model's $hidden. Row-level tables (users) are checked
    | row by row under each subscriber's RLS claims; reference tables whose
    | SELECT policy is `using (true)` for authenticated can use the cheaper
    | 'table' visibility.
    |
    |   'categories' => ['visibility' => 'table', 'can' => ['viewAny', App\Models\Category::class]],
    |   'menus' => ['visibility' => 'table', 'can' => ['viewAny', App\Models\Menu::class]],
    |   'users' => ['visibility' => 'row', 'hidden' => ['password', 'remember_token', 'otp_status_auth', 'session_user_second']],
    */
    'publications' => [],

    'channels' => [
        'table' => 'realtime.{table}',
        'user' => 'realtime.user.{id}',
        'room' => 'realtime.room.{room}',
    ],

    'event' => 'postgres_changes',

    'table_access' => RlsTableAccess::class,

    'subscriptions' => [
        'table' => 'realtime_subscriptions',
        'ttl_minutes' => 60 * 24,
    ],

    'user_provider' => null,

    'rooms' => [
        'authorizer' => AuthenticatedRoomAuthorizer::class,
        'member' => ['id', 'first_name', 'last_name'],
    ],

    // Same gates as the private channels (/api/broadcasting/auth).
    'routes' => [
        'enabled' => true,
        'prefix' => 'realtime/v1',
        'middleware' => ['api', 'auth:sanctum', 'user.is.blocked', 'otp.verified'],
    ],
];
