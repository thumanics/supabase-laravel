<?php

use SupabaseLaravel\Rls\Claims\DefaultClaimsProvider;

return [

    /*
    |--------------------------------------------------------------------------
    | Enable the package
    |--------------------------------------------------------------------------
    |
    | When false the `rls` middleware, Rls::asUser() and Rls::asService() run
    | their callback without opening a transaction or changing the role.
    |
    */
    'enabled' => env('RLS_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Database connection
    |--------------------------------------------------------------------------
    |
    | Connection the role/claims context is applied to. Null = default
    | connection. Only one connection is handled: Eloquent models bound to
    | another connection run outside the RLS context.
    |
    */
    'connection' => env('RLS_CONNECTION'),

    /*
    |--------------------------------------------------------------------------
    | Non PostgreSQL drivers
    |--------------------------------------------------------------------------
    |
    | 'noop'  : run the callback / request without any RLS context (default).
    | 'fail'  : throw SupabaseLaravel\Rls\Exceptions\UnsupportedDriverException.
    |
    */
    'non_pgsql' => env('RLS_NON_PGSQL', 'noop'),

    /*
    |--------------------------------------------------------------------------
    | PostgreSQL roles
    |--------------------------------------------------------------------------
    |
    | Names of the three NOLOGIN roles created by the package migration.
    | They are cluster-wide: the migration creates them only when missing and
    | never drops them. `SET LOCAL ROLE` is restricted to this closed list.
    |
    */
    'roles' => [
        'anon' => 'anon',
        'authenticated' => 'authenticated',
        'service' => 'service_role',
    ],

    /*
    |--------------------------------------------------------------------------
    | Role timeouts
    |--------------------------------------------------------------------------
    |
    | Supabase defaults: anon 3s, authenticated 8s, service_role none. Keys of
    | `roles` above; settings among statement_timeout,
    | idle_in_transaction_session_timeout and lock_timeout; values are
    | durations ('3s', '8000ms', '0' = no limit), null leaves the setting
    | alone.
    |
    | PostgreSQL applies ALTER ROLE ... SET at login only, never on SET ROLE:
    | the package migration records them on the roles (IN DATABASE, for the
    | tools that log in as these roles) and the `rls` middleware sets them
    | again, transaction-local, when it switches role. They win over
    | `rest.statement_timeout_ms` for the role that carries one.
    |
    */
    'role_timeouts' => [
        'anon' => [
            'statement_timeout' => env('RLS_ANON_STATEMENT_TIMEOUT', '3s'),
            'idle_in_transaction_session_timeout' => env('RLS_ANON_IDLE_IN_TRANSACTION_TIMEOUT'),
        ],
        'authenticated' => [
            'statement_timeout' => env('RLS_AUTHENTICATED_STATEMENT_TIMEOUT', '8s'),
            'idle_in_transaction_session_timeout' => env('RLS_AUTHENTICATED_IDLE_IN_TRANSACTION_TIMEOUT'),
        ],
        'service' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | auth.uid() type
    |--------------------------------------------------------------------------
    |
    | Supabase returns a uuid; this application's users.id is a bigint so the
    | `sub` claim (always a string in the JWT) is cast to bigint. Supported:
    | 'bigint', 'uuid', 'text'. Changing it after the migration ran requires
    | `php artisan migrate:fresh` or re-running the migration.
    |
    */
    'uid_type' => env('RLS_UID_TYPE', 'bigint'),

    /*
    |--------------------------------------------------------------------------
    | Claims
    |--------------------------------------------------------------------------
    */
    'claims' => [
        // Class implementing SupabaseLaravel\Rls\Contracts\ClaimsProvider.
        'provider' => DefaultClaimsProvider::class,

        // Value of the `iss` claim.
        'issuer' => env('RLS_CLAIMS_ISSUER', env('APP_URL', 'http://localhost')),

        // Request attributes set by the auth package (team contract).
        'session_attribute' => 'auth.session_id',
        'aal_attribute' => 'auth.aal',

        // Publish spatie/permission roles and permissions in app_metadata.
        'spatie' => true,
    ],

    /*
    |--------------------------------------------------------------------------
    | Middleware behaviour
    |--------------------------------------------------------------------------
    |
    | The `rls` middleware wraps the request in a transaction. It is rolled
    | back when the handler threw (the exception is rendered by Laravel into
    | a response carrying it) or when the response status is >= this value.
    | Set to null to commit whatever the status is.
    |
    */
    'rollback_from_status' => 400,

    /*
    |--------------------------------------------------------------------------
    | Table grants (deny by default)
    |--------------------------------------------------------------------------
    |
    | `anon` and `authenticated` have NO privilege on public tables unless
    | listed here (or granted from a migration with Rls::expose()). RLS then
    | decides which rows are visible. `service_role` gets ALL on every table.
    |
    | - exposed  : application tables reachable under the user's role. A plain
    |              table name grants select/insert/update/delete to anon and
    |              authenticated; use `'table' => ['authenticated']` to target
    |              roles, or `'table' => ['authenticated' => ['select']]` to
    |              restrict privileges.
    | - internal : tables Laravel and its packages read/write during a request
    |              (sessions, cache, tokens, permissions...). They are
    |              granted to anon and authenticated so the framework keeps
    |              working under the middleware. They are NOT protected by RLS;
    |              keep business data out of this list: per-user rows such as
    |              notifications, an activity log or job statuses belong to
    |              `exposed`, behind row policies.
    |
    | Grants are applied by the package migration for the tables that exist at
    | that time, and can be re-synchronised with `php artisan rls:sync-grants`.
    |
    */
    'grants' => [
        'exposed' => [
            // 'notes',
            // 'documents' => ['authenticated'],
        ],

        'internal' => [
            // Written by Laravel on anonymous and authenticated requests alike.
            'sessions',
            'password_reset_tokens',
            'cache',
            'cache_locks',
            'jobs',
            'job_batches',
            'failed_jobs',
            'personal_access_tokens',
            'otps',
            'telescope_entries',
            'telescope_entries_tags',
            'telescope_monitoring',
            'media',
            // Read by every request (spatie/permission, settings, translations);
            // written by signed-in administrators only.
            'permissions' => ['anon' => ['select'], 'authenticated'],
            'roles' => ['anon' => ['select'], 'authenticated'],
            'model_has_permissions' => ['anon' => ['select'], 'authenticated'],
            'model_has_roles' => ['anon' => ['select'], 'authenticated'],
            'role_has_permissions' => ['anon' => ['select'], 'authenticated'],
            'settings' => ['anon' => ['select'], 'authenticated'],
            'language_lines' => ['anon' => ['select'], 'authenticated'],
        ],

        // Columns anon and authenticated never read, even on a table they
        // read: they get SELECT on every OTHER column (column privileges),
        // from the grant sync and Rls::expose(). Their `select *` is then
        // refused: give the model of such a table
        // SupabaseLaravel\Rls\Eloquent\PermittedColumnsQuery as base query
        // builder, which names the readable columns under these roles. Only
        // list a table no code filters on its secret under these roles (a
        // token looked up after the `rls` middleware, say).
        'secret_columns' => [
            'users' => ['password', 'remember_token'],
        ],
    ],
];
