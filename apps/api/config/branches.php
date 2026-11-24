<?php

/*
|--------------------------------------------------------------------------
| Database branches (Studio > Branches, /api/studio/branches, branches:*)
|--------------------------------------------------------------------------
|
| A branch is a PostgreSQL database copied from the database of the
| installation (or of the current project in registry mode), with a login
| role of its own, to try a schema change before production. Creating and
| dropping databases and roles goes through the connection `platform_admin`
| (PLATFORM_ADMIN_DB_*: a role with CREATEDB and CREATEROLE), copying through
| pg_dump / pg_restore (PROJECTS_BACKUP_BIN_PATH or DB_DUMP_BINARY_PATH).
|
*/

return [

    // Prefix of the database and of the role of a branch (<prefix><16 random characters>).
    'name_prefix' => env('BRANCHES_DB_PREFIX', 'br_'),

    // Branches kept at the same time, per installation or project.
    'max' => max(1, (int) env('BRANCHES_MAX', 5)),

    // Hours a branch lives before `branches:prune` drops it (0: never).
    'ttl_hours' => max(0, (int) env('BRANCHES_TTL_HOURS', 168)),

    // `dump` (pg_dump / pg_restore) or `auto`: a branch WITH data is copied by
    // CREATE DATABASE ... TEMPLATE when nobody is connected to the source,
    // else dumped. A branch without data is always dumped (schema only).
    'strategy' => env('BRANCHES_STRATEGY', 'auto') === 'dump' ? 'dump' : 'auto',

    // The SQL editor, the schema designer and the row policies may write ON A
    // BRANCH whatever STUDIO_SQL_WRITES, STUDIO_SCHEMA_WRITES and
    // STUDIO_POLICY_WRITES say about the main database.
    'allow_writes' => (bool) env('BRANCHES_WRITES', true),

    // Merging applies schema changes to the main database: off unless asked.
    // `php artisan branches:merge` is not concerned.
    'allow_merge' => (bool) env('BRANCHES_MERGE', false),

    // A branch is refused while the source database lets every role connect
    // (CONNECT granted to PUBLIC): the role of the branch could reach it.
    'allow_open_source' => (bool) env('BRANCHES_ALLOW_OPEN_SOURCE', false),

    // Merge: how long a statement waits for a lock, and may run.
    'lock_timeout_ms' => max(100, (int) env('BRANCHES_LOCK_TIMEOUT_MS', 5000)),
    'statement_timeout_ms' => max(100, (int) env('BRANCHES_STATEMENT_TIMEOUT_MS', 60000)),

    // Hour of the daily `branches:prune`.
    'prune_at' => env('BRANCHES_PRUNE_AT', '04:10'),

    // `branches:prune` also drops the disposable databases of this
    // installation (config/declarative.php) that no row of the registry
    // names, once they are older than this.
    'orphan_minutes' => max(1, (int) env('BRANCHES_ORPHAN_MINUTES', 30)),
];
