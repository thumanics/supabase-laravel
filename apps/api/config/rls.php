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
    |              restrict privileges. A privilege keyed by name is limited to
    |              columns: `['select', 'update' => ['first_name']]`.
    | - internal : tables Laravel and its packages read/write during a request
    |              (sessions, cache, tokens, logs, permissions...). They are
    |              granted to anon and authenticated so the framework keeps
    |              working under the middleware. They are NOT protected by RLS;
    |              keep business data out of this list.
    |
    | Grants are applied by the package migration for the tables that exist at
    | that time, and can be re-synchronised with `php artisan rls:sync-grants`.
    |
    */
    'grants' => [
        'exposed' => [
            // Tables served by /rest/v1. Their row policies (transcribed from
            // the Orion policies) live in the migration
            // add_rls_policies_to_rest_tables; module_records is served by
            // /api only and has no RLS policy yet.
            //
            // users: the row policies let a member update their own row, so
            // `authenticated` may only UPDATE the profile columns (the
            // mass-assignable ones of App\Models\User plus country_id and
            // updated_at). Account state (password, email_verified_at,
            // is_blocked, otp_*, session_*, remember_token, slug, uuid) is
            // written by trusted code paths only: the classic /api routes,
            // which run as the connection role, and the service role
            // (UsersController, jobs). The migration above applies the same
            // grant; keep both in sync through this list.
            'users' => [
                'anon',
                'authenticated' => [
                    'select',
                    'insert',
                    'delete',
                    'update' => ['first_name', 'last_name', 'photo', 'email', 'birthday', 'phone', 'country_id', 'updated_at'],
                ],
            ],
            'categories',
            'countries',
            'menus',
            'modules',
            'module_records',
            // packages/storage tables served by /storage/v1 (RLS mode). Row
            // policies: migration add_rls_policies_to_storage_tables (same
            // grants). anon only reads: the public buckets and their objects.
            'storage_buckets' => ['anon' => ['select'], 'authenticated'],
            'storage_objects' => ['anon' => ['select'], 'authenticated'],
            'storage_resumable_uploads' => ['authenticated'],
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
            'job_statuses',
            'personal_access_tokens',
            'otps',
            'telescope_entries',
            'telescope_entries_tags',
            'telescope_monitoring',
            'activity_log',
            'notifications',
            'media',
            'temporyfiles',
            // Read by every request (spatie/permission, settings, translations);
            // written by signed-in administrators only. roles and permissions
            // are also served by /rest/v1 and carry RLS policies (any
            // authenticated account reads, admin writes). They are NOT granted
            // to anon: with RLS on and no anon policy, a SELECT would silently
            // return no row, and spatie/permission would cache that empty set
            // for everybody (PermissionRegistrar). Denied, the query fails
            // loudly instead.
            'permissions' => ['authenticated'],
            'roles' => ['authenticated'],
            'model_has_permissions' => ['anon' => ['select'], 'authenticated'],
            'model_has_roles' => ['anon' => ['select'], 'authenticated'],
            'role_has_permissions' => ['anon' => ['select'], 'authenticated'],
            'settings' => ['anon' => ['select'], 'authenticated'],
            'language_lines' => ['anon' => ['select'], 'authenticated'],
            'languages' => ['anon' => ['select'], 'authenticated' => ['select']],
            'themes' => ['anon' => ['select'], 'authenticated' => ['select']],
            'colors' => ['anon' => ['select'], 'authenticated' => ['select']],
            'app_settings_media' => ['anon' => ['select'], 'authenticated' => ['select']],
            // Per-user profile data loaded with the user.
            'user_languages',
            'preferences',
        ],
    ],
];
