<?php

/*
|--------------------------------------------------------------------------
| Declarative schemas (schema:dump, schema:diff, schema:apply, /api/cli/v1)
|--------------------------------------------------------------------------
|
| SQL files that describe the wanted state of the schema `public`. They are
| only ever executed in a disposable database (the one of a branch, see
| config/branches.php: PLATFORM_ADMIN_DB_* with CREATEDB and CREATEROLE);
| the main database receives the SQL computed from the catalogs. That SQL
| still carries what the files wrote (function bodies, policies, grants):
| a push is the SQL of whoever holds the token.
|
*/

return [

    // Where schema:dump writes and schema:diff / schema:apply read (relative to the application).
    'path' => env('SCHEMA_PATH', 'database/schema'),

    // `db push` of the CLI (POST /api/cli/v1/schema/push, scope schema:write)
    // applies to the main database: off unless this is on (and this only).
    'allow_push' => (bool) env('SCHEMA_PUSH', false),

    // A push by token whose diff makes the main database evaluate code of the
    // files (functions, checks, defaults, policies...), or opens something
    // (row level security, policies, grants, SECURITY DEFINER), is refused
    // whatever the client agreed to, unless the installation says so here.
    'allow_code_push' => (bool) env('DECLARATIVE_ALLOW_CODE_PUSH', false),
    'allow_security_push' => (bool) env('DECLARATIVE_ALLOW_SECURITY_PUSH', false),

    // What one diff may be given.
    'max_files' => max(1, (int) env('SCHEMA_MAX_FILES', 2000)),
    'max_bytes' => max(1024, (int) env('SCHEMA_MAX_BYTES', 8 * 1024 * 1024)),
    'max_statements' => max(1, (int) env('SCHEMA_MAX_STATEMENTS', 20000)),

    // The files run in the disposable database, where a partition bound, a
    // default or an index may evaluate their code: each statement is under
    // branches.statement_timeout_ms and branches.lock_timeout_ms (set again
    // before every one), the whole load under this time on the clock, and a
    // statement that names something defined later is tried again at most
    // this number of rounds.
    'timeout_ms' => max(100, (int) env('SCHEMA_TIMEOUT_MS', 120000)),
    'max_rounds' => max(1, (int) env('SCHEMA_MAX_ROUNDS', 100)),

    // The disposable database is in the registry of the branches before it
    // exists, for this long: `branches:prune` drops what a dead process left.
    'scratch_ttl_minutes' => max(5, (int) env('SCHEMA_SCRATCH_TTL_MINUTES', 15)),

    // Extensions of the main database that are NOT created in the disposable
    // database: they reach the network or the files of the server.
    'refused_extensions' => array_values(array_filter(array_map(
        static fn (string $name): string => strtolower(trim($name)),
        explode(',', (string) env('SCHEMA_REFUSED_EXTENSIONS', 'dblink,postgres_fdw,file_fdw,http,pg_net')),
    ))),
];
