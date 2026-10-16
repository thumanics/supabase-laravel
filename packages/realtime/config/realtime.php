<?php

use SupabaseLaravel\Realtime\Authorization\AuthenticatedRoomAuthorizer;
use SupabaseLaravel\Realtime\Authorization\RlsTableAccess;

return [

    /*
    |--------------------------------------------------------------------------
    | Enable the package
    |--------------------------------------------------------------------------
    |
    | When false nothing is captured, no channel is registered and the
    | realtime:listen command refuses to start.
    |
    */
    'enabled' => env('REALTIME_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Database connection
    |--------------------------------------------------------------------------
    |
    | Connection the outbox lives on (null = default). It must be the one the
    | rls package applies the user role to: the visibility of a row is checked
    | there. The LISTEN loop opens its own connection, cloned from this one,
    | so a long-lived LISTEN never shares a transaction with the checks.
    |
    */
    'connection' => env('REALTIME_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | Outbox
    |--------------------------------------------------------------------------
    |
    | Every change of a published table is written, by an AFTER trigger and in
    | the same transaction as the write, into this table; a pg_notify on
    | `channel` wakes the listener up once the transaction commits.
    | Equivalent of the WAL publication Supabase reads:
    | https://supabase.com/docs/guides/realtime/postgres-changes
    |
    */
    'outbox' => [
        'table' => 'realtime_outbox',

        // PostgreSQL NOTIFY channel (identifier, letters/digits/underscore).
        'channel' => env('REALTIME_NOTIFY_CHANNEL', 'realtime'),

        // Rows claimed per drain pass (one transaction, FOR UPDATE SKIP LOCKED).
        'batch' => 200,

        // A change that failed this many times is left aside (last_error says why).
        'max_attempts' => 5,

        // Published rows older than this are deleted on every drain pass.
        'retention_minutes' => 60 * 24,
    ],

    /*
    |--------------------------------------------------------------------------
    | Listener (php artisan realtime:listen)
    |--------------------------------------------------------------------------
    |
    | The listener drains the pending outbox at start-up, on every NOTIFY and
    | at least every `interval` seconds (nothing is lost while it was down).
    |
    */
    'listen' => [
        'interval' => (int) env('REALTIME_DRAIN_INTERVAL', 30),
    ],

    /*
    |--------------------------------------------------------------------------
    | Publications (opt-in, like Supabase's `supabase_realtime` publication)
    |--------------------------------------------------------------------------
    |
    | No table is published by default. Add a table here then run
    | `php artisan realtime:sync` (or Realtime::publish() from a migration).
    |
    | Each entry is either a table name (every event, row visibility) or an
    | array of options:
    |
    |   'events'     : subset of ['insert', 'update', 'delete'] the trigger fires on.
    |   'visibility' : 'row'   -> every change is re-checked, under the RLS
    |                             policies and the claims of each subscriber
    |                             (Rls::asUser), and sent on private-realtime.user.{id}
    |                             to the subscribers who can SELECT that row.
    |                             DELETE events, whose row no longer exists,
    |                             carry the primary key only and reach every
    |                             subscriber of the table (Supabase does the same:
    |                             "delete events are not filtered by RLS").
    |                  'table' -> every subscriber of private-realtime.{table}
    |                             receives every change, in one broadcast. Only
    |                             for tables whose SELECT policy is uniform
    |                             (`using (true)` for authenticated).
    |   'hidden'     : columns removed from the payload on top of the ones the
    |                  authenticated role has no SELECT privilege on.
    |   'can'        : Gate check for joining private-realtime.{table}, e.g.
    |                  ['viewAny', App\Models\Category::class]. Without it the
    |                  SELECT privilege of the authenticated role on the table
    |                  is required (see `table_access`).
    |
    | The old record of an UPDATE/DELETE is limited to the primary key unless
    | the table has `REPLICA IDENTITY FULL`, like Supabase.
    |
    */
    'publications' => [
        // 'categories' => ['visibility' => 'table', 'can' => ['viewAny', App\Models\Category::class]],
        // 'users' => ['visibility' => 'row', 'hidden' => ['password', 'remember_token']],
    ],

    /*
    |--------------------------------------------------------------------------
    | Channels
    |--------------------------------------------------------------------------
    |
    | Names without the `private-` / `presence-` prefix that Laravel adds.
    | {table} is the published table, {id} the user id, {room} a free name
    | for presence + client-to-client broadcast.
    |
    */
    'channels' => [
        'table' => 'realtime.{table}',
        'user' => 'realtime.user.{id}',
        'room' => 'realtime.room.{room}',
    ],

    // Name of the broadcast event carrying a database change.
    'event' => 'postgres_changes',

    /*
    |--------------------------------------------------------------------------
    | Table access (joining private-realtime.{table})
    |--------------------------------------------------------------------------
    |
    | Class implementing SupabaseLaravel\Realtime\Contracts\TableAccessAuthorizer.
    | The default refuses unverified and blocked accounts, honours the `can`
    | option of the publication, and otherwise requires the SELECT privilege
    | of the authenticated role on the table.
    |
    */
    'table_access' => RlsTableAccess::class,

    /*
    |--------------------------------------------------------------------------
    | Subscriptions (row visibility)
    |--------------------------------------------------------------------------
    |
    | Joining private-realtime.{table} records (user, table, socket) so the
    | listener knows who to run the row check for, like Supabase's
    | realtime.subscription table. Pusher does not tell us when a socket
    | leaves a private channel, so a subscription expires after `ttl_minutes`
    | (a client re-authorises on every reconnection anyway).
    |
    */
    'subscriptions' => [
        'table' => 'realtime_subscriptions',
        'ttl_minutes' => 60 * 24,
    ],

    // Auth user provider that loads a subscriber from the recorded id
    // (null = the provider of the default guard).
    'user_provider' => null,

    /*
    |--------------------------------------------------------------------------
    | Rooms (presence + client-to-client broadcast)
    |--------------------------------------------------------------------------
    |
    | presence-realtime.room.{room}: who is online in a room, and messages
    | between clients (Pusher client events, or POST /realtime/v1/broadcast
    | relayed by the server). Who may join is decided by the authorizer, a
    | class implementing SupabaseLaravel\Realtime\Contracts\RoomAuthorizer:
    | the default admits every verified, unblocked account to every room and
    | publishes `member` as presence information.
    | https://supabase.com/docs/guides/realtime/presence
    | https://supabase.com/docs/guides/realtime/broadcast
    |
    */
    'rooms' => [
        'authorizer' => AuthenticatedRoomAuthorizer::class,

        // Attributes of the user published to the other members of a room.
        'member' => ['id', 'first_name', 'last_name'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    |
    | POST {prefix}/broadcast {room, event, payload}: relays a message to the
    | other members of a room the caller may join (server-side alternative to
    | Pusher client events, which Soketi disables unless
    | SOKETI_DEFAULT_APP_ENABLE_CLIENT_MESSAGES=true).
    |
    */
    'routes' => [
        'enabled' => true,
        'prefix' => 'realtime/v1',
        'middleware' => ['api', 'auth:sanctum'],
    ],
];
