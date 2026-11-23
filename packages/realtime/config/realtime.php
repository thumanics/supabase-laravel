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
    |                             to the subscribers who can SELECT that row
    |                             and whose account is still active (verified,
    |                             not blocked) at that moment. DELETE events,
    |                             whose row no longer exists, carry the primary
    |                             key only and reach every active subscriber of
    |                             the table (Supabase does the same: "delete
    |                             events are not filtered by RLS").
    |                  'table' -> every subscriber of private-realtime.{table}
    |                             receives every change, in one broadcast. Only
    |                             for tables whose SELECT policy is uniform
    |                             (`using (true)` for authenticated).
    |   'hidden'     : columns the capture trigger never stores in the outbox
    |                  (trigger arguments) and the payload never carries, on
    |                  top of the ones the authenticated role has no SELECT
    |                  privilege on. Re-run `realtime:sync` after changing it.
    |   'model'      : Eloquent class whose $hidden attributes join `hidden`
    |                  (e.g. App\Models\User::class -> password, remember_token).
    |   'can'        : Gate check for joining private-realtime.{table}, e.g.
    |                  ['viewAny', App\Models\Category::class]. Without it the
    |                  SELECT privilege of the authenticated role on the table
    |                  is required (see `table_access`).
    |
    | The old record of an UPDATE/DELETE: in 'row' visibility the primary key
    | only, whatever the REPLICA IDENTITY (the old row was never checked
    | against the subscriber's policies); in 'table' visibility the key, or
    | the full row when the table has `REPLICA IDENTITY FULL`, like Supabase.
    |
    | The outbox table and the subscriptions table can never be published
    | (the trigger would recurse on its own insert).
    |
    */
    'publications' => [
        // 'categories' => ['visibility' => 'table', 'can' => ['viewAny', App\Models\Category::class]],
        // 'users' => [
        //     'visibility' => 'row',
        //     'model' => App\Models\User::class,   // + $hidden: password, remember_token
        //     'hidden' => ['otp_enabled', 'otp_status_auth', 'session_normal', 'session_expiration', 'session_user_second', 'confirmed'],
        // ],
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

    // Broadcast connection whose Pusher client terminates the websocket
    // connections of a blocked account (Realtime::terminateConnections);
    // null (tests, `log` / `null` broadcasters) terminates nothing.
    'terminate' => [
        'connection' => env('REALTIME_TERMINATE_CONNECTION', 'pusher'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Rooms (presence + client-to-client broadcast)
    |--------------------------------------------------------------------------
    |
    | presence-realtime.room.{room}: who is online in a room, and messages
    | between clients (Pusher client events, or POST /realtime/v1/broadcast
    | relayed by the server). Who may join is decided by the authorizer, a
    | class implementing SupabaseLaravel\Realtime\Contracts\RoomAuthorizer.
    | The default is closed: it admits a verified, unblocked account to the
    | rooms listed in `open` only (names or `*` patterns) and, while that
    | list is empty, to no room at all; it publishes `member` as presence
    | information. Same rule for the server-side relay.
    | https://supabase.com/docs/guides/realtime/presence
    | https://supabase.com/docs/guides/realtime/broadcast
    |
    */
    'rooms' => [
        'authorizer' => AuthenticatedRoomAuthorizer::class,

        // Rooms the default authorizer admits: exact names or `*` patterns
        // ('lobby', 'support-*'; a room name has no dot). Empty = no room.
        'open' => [],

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

    /*
    |--------------------------------------------------------------------------
    | Administration ({prefix}/admin, the Studio "Realtime" screen)
    |--------------------------------------------------------------------------
    |
    | GET/POST/DELETE {prefix}/admin/publications and GET
    | {prefix}/admin/outbox/stats, behind the middleware of `routes` and for
    | the users holding one of these roles (spatie/laravel-permission), never
    | a blocked account. No role: nobody. The publications declared above stay
    | read-only; the ones created there live in `realtime_publications`.
    |
    */
    'admin_roles' => ['admin'],

    /*
    |--------------------------------------------------------------------------
    | What the Studio can never publish
    |--------------------------------------------------------------------------
    |
    | `unpublishable`: tables (names or `*` patterns) the admin API refuses
    | with a 422, never lists as publishable and ignores when a row of
    | `realtime_publications` names one: tokens, sessions, one-time codes,
    | signing keys, queue and cache internals. A publication of the config
    | above is the developer's own decision and is not filtered.
    |
    | `always_hidden`: columns (names or `*` patterns) a publication created
    | from the Studio always hides, whatever the request says, on top of the
    | $hidden attributes of the Eloquent model of the table (the models of
    | `models`, of the auth providers and of app/Models).
    |
    | A table whose SELECT policies filter by row can only be published with
    | the `row` visibility there.
    |
    */
    'unpublishable' => [
        'personal_access_tokens', 'password_reset_tokens', 'password_resets', 'sessions',
        'migrations', 'jobs', 'job_batches', 'failed_jobs', 'job_statuses', 'cache', 'cache_locks',
        'otps', 'auth_*', 'oauth_*', 'telescope_*', 'storage_object_links', 'storage_resumable_uploads',
        'webhooks', 'webhook_deliveries', 'settings', 'sync_*',
    ],

    'always_hidden' => ['password', 'remember_token', '*password*', '*secret*', '*token*'],

    // Table => Eloquent class, for a model that lives outside app/Models.
    'models' => [],

    // Seconds the listener keeps the publications of `realtime_publications`
    // before reading them again: a table published or unpublished from the
    // Studio is taken into account by the listener within that delay.
    'publications_ttl' => (int) env('REALTIME_PUBLICATIONS_TTL', 5),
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

    /*
    |--------------------------------------------------------------------------
    | Broadcast from the Database and Broadcast Replay
    |--------------------------------------------------------------------------
    |
    | realtime.send(payload, event, topic, private) writes one row in `table`;
    | the listener relays it to the channel of its topic and the row is kept
    | `retention_days` for the replay (GET {prefix}/replay), then pruned by
    | `php artisan realtime:prune-broadcasts`.
    |
    | `execute_roles`: the database roles that may call the functions (never
    | PUBLIC nor anon). A trigger fired by a write made under `authenticated`
    | must therefore live in a SECURITY DEFINER function, unless that role is
    | listed here - which lets every signed-in account send to any topic
    | through SQL it can run.
    |
    | `replay.authorizer`: class deciding who may replay a private channel
    | (Contracts\TopicAuthorizer); default: the channel callbacks of the
    | application, the rule of the join.
    |
    */

    'broadcast' => [
        'table' => 'realtime_broadcasts',
        'retention_days' => (int) env('REALTIME_BROADCAST_RETENTION_DAYS', 3),
        'execute_roles' => ['service_role'],
        'replay' => [
            'default_limit' => 25,
            'max_limit' => (int) env('REALTIME_REPLAY_MAX_LIMIT', 100),
            'authorizer' => null,
        ],
    ],

];
