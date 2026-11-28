<?php

use App\Services\ThirdPartyAuth\PlatformClaimsProvider;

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
        'provider' => PlatformClaimsProvider::class,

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
            // add_rls_policies_to_rest_tables.
            //
            // users: the row policies let a member update their own row, so
            // `authenticated` may only UPDATE the profile columns (the
            // mass-assignable ones of App\Models\User plus country_id and
            // updated_at). Account state (password, email_verified_at,
            // is_blocked, otp_*, session_*, remember_token, slug, uuid) is
            // written by trusted code paths only: the classic /api routes,
            // which run as the connection role, and the service role
            // (UsersController, jobs). The migration above applies the same
            // grant; keep both in sync through this list. SELECT never covers
            // password nor remember_token (secret_columns below).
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

            // Per-user tables served by /api only, protected by the row
            // policies of the migration add_rls_policies_to_api_tables (the
            // rules of their controllers and Policies). The migration applies
            // these grants; keep both in sync through this list.
            //
            // module_records: rows of a managed module, read and written by
            // the accounts the module is open to. The row policies let a
            // member rewrite the rows of a module they may edit, so
            // `authenticated` may only UPDATE the document, the soft-delete
            // flag and updated_at: module_id, created_by and created_at are
            // frozen once written (the controller sets them on creation).
            'module_records' => [
                'authenticated' => ['select', 'insert', 'delete', 'update' => ['data', 'deleted_at', 'updated_at']],
            ],
            // documents: the owner reads, creates, updates and deletes.
            'documents' => ['authenticated'],
            // temporyfiles: chunked uploads in progress, owner only (the row
            // policies limit writes to unconfirmed uploads).
            'temporyfiles' => ['authenticated'],
            // user_languages: the user themself or an administrator.
            'user_languages' => ['authenticated'],
            // notifications: the recipient reads and marks read; the rows are
            // written by observers (service role), /api and jobs.
            'notifications' => [
                'authenticated' => ['select', 'update' => ['read_at', 'updated_at']],
            ],
            // activity_log: the causer reads their entries, administrators
            // everything; written by observers (service role) and /api.
            'activity_log' => ['authenticated' => ['select']],
            // job_statuses: the owner follows their jobs; written by the jobs.
            'job_statuses' => ['authenticated' => ['select']],
            // otps (benbjurstrom/otpz): the owner reads their own codes; the
            // login flow writes them on /api, outside any RLS context.
            'otps' => ['authenticated' => ['select']],
            // personal_access_tokens (Sanctum): the owner reads their own
            // tokens; issued, touched and revoked by the auth guard and /api
            // outside any RLS context, or under the service role. Never the
            // hash of the token itself (secret_columns below).
            'personal_access_tokens' => ['authenticated' => ['select']],
            // packages/storage tables served by /storage/v1 (RLS mode). Row
            // policies: migration add_rls_policies_to_storage_tables (same
            // grants). anon only reads: the public buckets and their objects.
            'storage_buckets' => ['anon' => ['select'], 'authenticated'],
            'storage_objects' => ['anon' => ['select'], 'authenticated'],
            'storage_resumable_uploads' => ['authenticated'],
            // Links between entities and storage objects (users.photo...). Row
            // policies: migration add_rls_policies_to_storage_object_links_table.
            'storage_object_links' => ['authenticated'],
            // packages/cron tables served by /api/cron (Supabase Cron
            // equivalent). Row policies: migration add_rls_policies_to_cron_tables
            // (administrators only, same grants); the scheduler and the queue
            // worker write them as the connection role.
            'cron_jobs' => ['authenticated'],
            'cron_job_runs' => ['authenticated'],
            // Chat (phase 10), served by /api/chat under the `rls` middleware.
            // Row policies, guards and the same grants: migration
            // create_chat_tables. Messages are never hard-deleted by a user
            // and the columns the database maintains are not writable.
            'chat_channels' => [
                'authenticated' => ['select', 'insert', 'delete', 'update' => ['name', 'topic', 'type', 'avatar_path', 'updated_at']],
            ],
            'chat_members' => [
                'authenticated' => ['select', 'insert', 'delete', 'update' => ['role', 'updated_at']],
            ],
            'chat_reads' => ['authenticated'],
            // payments (mobile money): the owner reads their payments; every
            // write is the server's (service role, /api as the connection
            // role). Row policy: migration create_payments_tables.
            'payments' => ['authenticated' => ['select' => [
                'id', 'user_id', 'provider', 'status', 'amount', 'currency', 'description', 'metadata', 'reference',
                'provider_reference', 'provider_status', 'redirect_url', 'phone_masked', 'failure_reason',
                'paid_at', 'last_checked_at', 'created_at', 'updated_at',
            ]]],
            'chat_messages' => [
                'authenticated' => ['select', 'insert', 'update' => [
                    'body', 'attachments', 'mentions', 'edited_at', 'pinned_at', 'pinned_by', 'deleted_at', 'updated_at',
                ]],
            ],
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
            'telescope_entries',
            'telescope_entries_tags',
            'telescope_monitoring',
            // spatie/laravel-medialibrary rows (user photos, document files):
            // the package's own logic (model_type / model_id point at the
            // owner, conversions and URLs are resolved by the package), until
            // uploads go through packages/storage and its RLS migration.
            'media',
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
            // Global display preferences (Helpers::DbDateFormat): no user column.
            'preferences',
        ],

        // Columns anon and authenticated never read, even where they read the
        // table (advisor rule secret_columns): the grant sync, the RLS
        // foundations, Rls::expose() and the migration
        // hide_secret_columns_from_api_roles give them SELECT on every OTHER
        // column. A `select *` of theirs is then refused, so App\Models\User
        // names its readable columns under these roles (PermittedColumnsQuery):
        // /rest/v1/users, its embeds and the relations loaded under `rls`
        // keep working. Sanctum finds and touches a token in `auth:sanctum`,
        // before the `rls` middleware switches role, and the webhooks
        // screens (/api/webhooks) run as the connection role: nothing of the
        // application reads personal_access_tokens or webhooks whole under
        // anon / authenticated. A column added later to one of these tables
        // is readable by them after the next `php artisan rls:sync-grants`.
        'secret_columns' => [
            'users' => ['password', 'remember_token'],
            'personal_access_tokens' => ['token'],
            'webhooks' => ['secret'],
        ],
    ],
];
