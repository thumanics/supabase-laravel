<?php

/*
|--------------------------------------------------------------------------
| Offline synchronisation: GET /sync/v1/pull (packages/sync)
|--------------------------------------------------------------------------
|
| A change journal written by triggers on the tables below, and an
| incremental pull that returns what the caller may see now, read through
| the Data API's own services (Orion policies, hidden columns, Row Level
| Security). Authentication, gates and RLS come from `rest.auth_middleware`
| and `rest.rls_middleware`.
| Defaults and every option: packages/sync/config/sync.php.
|
| After changing `tables`: php artisan sync:install
|
*/

return [

    // false: the route is not registered (404); the triggers stay.
    'enabled' => env('SYNC_ENABLED', true),

    'prefix' => 'sync/v1',

    'middleware' => ['rest.errors', 'api'],

    // Requests per minute and per caller, on top of the `api` limiter.
    'rate_limit' => (int) env('SYNC_RATE_LIMIT', 120),

    // Tables of `rest.resources`, each with a single-column primary key, and
    // their visibility. `shared` ASSERTS that every signed-in caller who may
    // list the table sees every row of it: the answer then names the keys that
    // were deleted or left the list. `row_scoped` (what a table without a mode
    // is) means the rows depend on who asks (a policy per row): the answer
    // never names a key it does not return as a row, it only says `sweep` and
    // the client checks the keys it holds against the Data API. Only declare
    // `shared` for reference data.
    'tables' => [
        'countries' => 'shared',
        'categories' => 'shared',
        'menus' => 'shared',
        'roles' => 'shared',
        'permissions' => 'shared',
    ],

    // Days a journal entry is kept (longer than the longest session).
    'retention_days' => (int) env('SYNC_RETENTION_DAYS', 35),

    'default_page_size' => 200,

    'max_page_size' => 1000,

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
