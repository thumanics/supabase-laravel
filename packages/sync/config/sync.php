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

    // GET /{prefix}/pull, POST /{prefix}/push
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

    /*
    |--------------------------------------------------------------------------
    | Push (step 3): POST /{prefix}/push, updates of EXISTING rows
    |--------------------------------------------------------------------------
    |
    | A client that edited rows without a network sends its mutations here:
    | `{id, table, key, changes, base}`. Each one is applied through the Data
    | API's own write path (Orion policies, Form Requests, hooks, Row Level
    | Security, under the caller's role and claims), in a savepoint of its own,
    | and answered with `applied`, `duplicate`, `conflict`, `rejected` or
    | `gone`. A table is READ-ONLY for synchronisation (pull only) unless it is
    | listed in `tables` below.
    |
    */
    'push' => [

        // false: the route is not registered (404).
        'enabled' => env('SYNC_PUSH_ENABLED', true),

        // Mutations per request, request body in bytes, changed columns per
        // mutation, requests per minute and per caller.
        'max_mutations' => 50,
        'max_bytes' => 262144,
        'max_changes' => 30,
        'rate_limit' => (int) env('SYNC_PUSH_RATE_LIMIT', 30),

        // Live rows of `sync_mutations` one account may hold: beyond it a push
        // is refused (429, SYNC041) until the retention frees some.
        'max_ledger_rows_per_user' => (int) env('SYNC_PUSH_MAX_LEDGER_ROWS', 50000),

        // Days the ledger of handled mutations (`sync_mutations`) is kept:
        // longer than the longest offline period of a device (a session lasts
        // 30 days at most and the journal is kept 35), so that a mutation sent
        // again after a lost answer is still recognised. `sync:prune`
        // removes the older ones.
        'retention_days' => (int) env('SYNC_PUSH_RETENTION_DAYS', 45),

        /*
        | The tables that accept pushed updates (they must also be in
        | `sync.tables`), each with:
        |
        |  - `columns`: the columns a mutation may change. Never wider than the
        |    model's own writable list (fillable, not hidden, not the key, not
        |    a timestamp); an unknown or non-writable column REFUSES the
        |    mutation, it is never ignored;
        |  - `last_write_wins`: false (default) = a mutation whose `base` no
        |    longer matches the server is a CONFLICT and writes nothing; true =
        |    no check at all, the last one to arrive wins; a list of columns =
        |    no check for those columns only.
        |
        | `categories` is the pilot: a small, administrator-managed reference
        | table whose edits rarely collide, validated by CategoryRequest and
        | guarded by CategoryPolicy. `position_*` are instructions to reorder,
        | not data, and `slug` must not move under the URLs that use it.
        */
        'tables' => [
            'categories' => [
                'columns' => ['name', 'icon', 'navigation_type', 'order'],
                'last_write_wins' => false,
            ],
        ],
    ],

];
