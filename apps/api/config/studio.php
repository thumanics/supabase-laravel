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
        // Where a read runs: the replica when DB_READ_HOST is set (a long
        // query then costs the primary nothing). A write always runs on
        // the default connection.
        'read_connection' => env('DB_READ_HOST') ? 'pgsql_read' : null,
        'timeout_ms' => (int) env('STUDIO_SQL_TIMEOUT_MS', 10000),
        'max_rows' => (int) env('STUDIO_SQL_MAX_ROWS', 500),
        'masked_columns' => '/pass(word)?|secret|token|code_hash|private_key|otp_code/i',
    ],

    /*
    |--------------------------------------------------------------------------
    | Row policies (Studio > Row policies, /api/studio/policies)
    |--------------------------------------------------------------------------
    |
    | Administrators always read the row level security of the tables. With
    | `allow_writes` (STUDIO_POLICY_WRITES=true) they also create and drop
    | policies and switch RLS on a table: that decides who reads and writes
    | what, so it is off unless asked for. Every change is logged.
    |
    */

    'policies' => [
        'allow_writes' => (bool) env('STUDIO_POLICY_WRITES', false),
    ],

];
