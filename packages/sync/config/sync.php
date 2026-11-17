<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Offline synchronisation of the Data API (step 2: change journal + pull)
    |--------------------------------------------------------------------------
    |
    | A trigger on every synchronised table writes one row per insert, update
    | or delete into `sync_changes` (the table, the key as text, the
    | operation, the transaction id), inside the writer's transaction. The
    | pull endpoint hands a client what changed since its cursor, reading the
    | rows again through the Data API's own reader (Orion policies, hidden
    | columns, Row Level Security): the journal never holds a row's content.
    |
    | When false the route is not registered (404); the triggers stay.
    |
    */

    'enabled' => env('SYNC_ENABLED', true),

    // GET /{prefix}/pull
    'prefix' => 'sync/v1',

    // Before the authentication and Row Level Security stacks taken from the
    // Data API (`rest.auth_middleware`, `rest.rls_middleware`).
    'middleware' => ['rest.errors', 'api'],

    // Requests per minute and per caller, on top of the `api` limiter.
    'rate_limit' => (int) env('SYNC_RATE_LIMIT', 120),

    /*
    | The synchronised tables (names of `rest.resources`), as a map of
    | name => visibility, or a list of names (each `row_scoped`).
    |
    |  - `shared` asserts that every signed-in caller who may list the table
    |    sees every row: a pull then names the keys that were deleted or that
    |    left the list (`deleted`, `removed`);
    |  - `row_scoped` (the default) means the rows depend on the caller: a
    |    pull returns the rows the caller may see and, when keys were deleted
    |    or not returned, only `sweep: true`; the client then checks the keys
    |    it holds against GET /rest/v1 itself. No key of a row the caller does
    |    not see is ever named.
    |
    | Each table needs a single-column primary key. `php artisan sync:install` puts the trigger
    | on these tables, `sync:install --remove` takes it off; the migration of
    | the package installs the ones that exist. Changing this list means
    | running `sync:install` again.
    */
    'tables' => [
        'countries' => 'shared',
        'categories' => 'shared',
        'menus' => 'shared',
        'roles' => 'shared',
        'permissions' => 'shared',
    ],

    /*
    | Tables (names or `*` patterns) that can never be synchronised, on top of
    | `realtime.unpublishable` (tokens, sessions, queue and cache internals),
    | whose rule is reused when the realtime package is installed.
    */
    'never' => ['sync_*', 'personal_access_tokens', 'password_reset_tokens', 'sessions', 'migrations', 'otps', 'auth_*', 'oauth_*', 'settings'],

    // Days a journal entry is kept. Longer than the longest session (30 days):
    // a client whose cursor is older is told to start again (`resync`).
    'retention_days' => (int) env('SYNC_RETENTION_DAYS', 35),

    // Rows of a snapshot page, or journal entries of an incremental page.
    'default_page_size' => 200,

    'max_page_size' => 1000,

    // Tables in one pull request.
    'max_tables' => 10,

];
