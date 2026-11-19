<?php

use App\Sync\ModuleRecordsSource;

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

    'middleware' => ['rest.errors', 'api', 'feature:sync'],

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
        // The records of the runtime modules: who sees which row follows the roles of each module and its
        // enabled flag, so never the same for everyone: `row_scoped` (the safe default, swept by the device).
        'module_records' => 'row_scoped',
    ],

    // Tables the application serves itself (no Data API resource): table => SyncSource class.
    'sources' => [
        'module_records' => ModuleRecordsSource::class,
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

        // Conflicting columns a `merged` / `conflict` answer reports in detail.
        'max_conflicts' => 30,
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
        |  - `operations`: which kinds of mutation the table accepts, among `update`
        |    (the default), `insert` and `delete`. An insert needs an identifier made
        |    on the device: a block reserved with POST /{prefix}/reserve for a table
        |    with an integer sequence key, a UUID v4 / v7 for a table with a uuid key;
        |  - `last_write_wins`: false (default) = a mutation whose `base` no
        |    longer matches the server is a CONFLICT and writes nothing; true =
        |    no check at all, the last one to arrive wins; a list of columns =
        |    no check for those columns only.
        |
        |  - `merge` (step 5): `strict` (default) = a changed column that moved on
        |    the server makes the WHOLE mutation a conflict, nothing is written;
        |    `fields` = the columns the server did not touch are applied, the
        |    others are reported (`merged`), only those stay in conflict;
        |    WARNING: with `fields` only the columns actually written reach the
        |    Form Request, so a rule that links several fields (an end date after
        |    a start date, "one of these two is required") is NOT checked against
        |    the columns that stay as they are. A table whose Form Request has
        |    cross-field rules MUST declare `groups` for those columns, or stay
        |    `strict`. A group or `merge_columns` entry naming a column that cannot
        |    be pushed makes the whole table `strict` (and logs a warning);
        |  - `merge_columns`:`[column => 'strict'|'fields']`, overrides `merge`
        |    for one column (a conflict on a strict column is all or nothing);
        |  - `groups`: `[[col_a, col_b], ...]` columns that change together (a
        |    start and an end date): a conflict on one member of the mutation is
        |    a conflict of all of them, none is written.
        |
        | `categories` is the pilot: a small, administrator-managed reference
        | table whose edits rarely collide, validated by CategoryRequest and
        | guarded by CategoryPolicy. `position_*` are instructions to reorder,
        | not data, and `slug` must not move under the URLs that use it.
        */
        'tables' => [
            // Records of the runtime modules (`max_changes` = modules.max_fields: a record may carry every field of its module). A mutation names `data__<field key>` columns (never the document
            // as one blob): each key of the document merges on its own. Validated by ModuleRecordValidator,
            // authorized by ModuleRecordAccess, exactly as ModuleRecordController does.
            'module_records' => ['max_changes' => 100, 'last_write_wins' => false, 'merge' => 'fields', 'operations' => ['update', 'insert', 'delete']],
            'categories' => [
                'columns' => ['name', 'icon', 'navigation_type', 'order'],
                'last_write_wins' => false,
                // Step 5: the columns of a row merge one by one.
                'merge' => 'fields',
                'merge_columns' => [],
                'groups' => [],
                // Step 4: rows may also be created (with a reserved id) and deleted offline.
                'operations' => ['update', 'insert', 'delete'],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Identifier reservation (step 4): POST /{prefix}/reserve
    |--------------------------------------------------------------------------
    |
    | A device that creates rows of a table with an integer sequence key offline
    | is handed, while online, a block of ids taken from the table's own sequence
    | (nextval): no other writer can receive one of them, so a row created
    | offline with one never collides with an online insert. A block belongs to
    | the account that asked and each id is spent once. Ids that expire unused
    | are burnt, never handed out again.
    |
    */
    'reserve' => [

        // Ids per request; a smaller request is rounded up to `min_block`.
        'max_block' => 100,
        'min_block' => 10,

        // Unexpired blocks an account may hold per table (each is a row every lookup scans).
        'max_blocks' => 20,

        // Ids an account may hold unspent and unexpired, per table.
        'max_outstanding' => 500,

        // Ids an account may be handed in 24 hours, per table (the sequence cannot be burnt faster).
        'max_per_day' => 1000,

        // Days before a block expires: longer than the longest offline period
        // of a device (a session lasts 30 days at most). `sync:prune` removes it.
        'ttl_days' => (int) env('SYNC_RESERVE_TTL_DAYS', 60),

        // Requests per minute and per caller.
        'rate_limit' => (int) env('SYNC_RESERVE_RATE_LIMIT', 10),
    ],

];
