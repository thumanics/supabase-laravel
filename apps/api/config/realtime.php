<?php

use App\Services\Chat\ChatRoomAuthorizer;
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

    // LISTEN needs a session of its own: behind a pooler (DB_DIRECT_HOST set)
    // the listener uses the direct connection.
    'connection' => env('REALTIME_CONNECTION') ?: (env('DB_DIRECT_HOST') ? 'pgsql_direct' : null),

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
    | /rest/v1 here and run `php artisan realtime:sync`. `hidden` columns are
    | never stored in the outbox (trigger arguments) nor sent; `model` adds
    | the model's $hidden to the list. Row-level tables (users) are checked
    | row by row under each subscriber's RLS claims, on an account that is
    | still active; reference tables whose SELECT policy is `using (true)`
    | for authenticated can use the cheaper 'table' visibility. The old
    | record of a row-level table is its key only.
    |
    |   'categories' => ['visibility' => 'table', 'can' => ['viewAny', App\Models\Category::class]],
    |   'menus' => ['visibility' => 'table', 'can' => ['viewAny', App\Models\Menu::class]],
    |   'users' => [
    |       'visibility' => 'row',
    |       'model' => App\Models\User::class,   // + $hidden: password, remember_token
    |       'hidden' => ['otp_enabled', 'otp_status_auth', 'session_normal', 'session_expiration', 'session_user_second', 'confirmed'],
    |   ],
    */
    'publications' => [
        // Chat (phase 10): row visibility, so a message only reaches the
        // members of its channel (policies of the migration
        // create_chat_tables). A deletion is an update (soft delete).
        'chat_messages' => ['visibility' => 'row', 'events' => ['insert', 'update']],
        // Somebody joined, left or changed role. A DELETE only carries the
        // id of the membership, to every subscriber, as documented.
        'chat_members' => ['visibility' => 'row', 'events' => ['insert', 'update', 'delete']],
    ],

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

    // Broadcast connection whose Pusher client terminates the websocket
    // connections of a blocked account (Realtime::terminateConnections);
    // null (tests, `log` / `null` broadcasters) terminates nothing.
    'terminate' => [
        'connection' => env('REALTIME_TERMINATE_CONNECTION', 'pusher'),
    ],

    // Closed by default: only the rooms listed in `open` (names or `*`
    // patterns) can be joined / relayed to, by verified unblocked accounts.
    'rooms' => [
        // Chat rooms (`chat-{channel id}`, `chat-lobby`) are decided by the
        // chat; every other room keeps the default rule of the package.
        'authorizer' => ChatRoomAuthorizer::class,
        'open' => [],
        'member' => ['id', 'first_name', 'last_name'],
    ],

    // Same gates as the private channels (/api/broadcasting/auth).
    'routes' => [
        'enabled' => true,
        'prefix' => 'realtime/v1',
        'middleware' => ['api', 'feature:realtime', 'auth:sanctum', 'user.is.blocked', 'otp.verified'],
    ],
    /*
    |--------------------------------------------------------------------------
    | Memory of the subscribers during a burst
    |--------------------------------------------------------------------------
    |
    | Each change is checked for every subscriber of its table. The account
    | and its claims (roles, permissions) are kept this many milliseconds so
    | a burst does not load them again for every change (about four times
    | more deliveries per second). The price: a blocked account or a role
    | taken away stops counting within that delay. 0 = always load again.
    |
    */

    'subscriber_cache_ms' => (int) env('REALTIME_SUBSCRIBER_CACHE_MS', 2000),

];
