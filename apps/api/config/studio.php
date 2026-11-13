<?php

return [

    /*
    |--------------------------------------------------------------------------
    | SQL editor (Studio > SQL, POST /api/studio/sql)
    |--------------------------------------------------------------------------
    |
    | Administrators only. A query runs alone (one statement), in a READ ONLY
    | transaction that is always rolled back, with a statement timeout and a
    | cap on the rows sent back; each run is written to the activity log.
    |
    | `allow_writes`: also accept `write: true` (INSERT / UPDATE / DELETE /
    | DDL, committed). Off unless STUDIO_SQL_WRITES=true: whoever may write
    | SQL here can do anything the application's database role can.
    | `masked_columns`: result columns whose name matches are shown masked
    | (a safeguard against reading a secret by accident, not a boundary).
    |
    */

    'sql' => [
        'allow_writes' => (bool) env('STUDIO_SQL_WRITES', false),
        'timeout_ms' => (int) env('STUDIO_SQL_TIMEOUT_MS', 10000),
        'max_rows' => (int) env('STUDIO_SQL_MAX_ROWS', 500),
        'masked_columns' => '/pass(word)?|secret|token|code_hash|private_key|otp_code/i',
    ],

];
