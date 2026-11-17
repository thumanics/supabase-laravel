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

];
