<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Enable the package
    |--------------------------------------------------------------------------
    |
    | When false no scheduled job is registered in the Laravel scheduler and
    | the /cron routes are not served. The tables stay in place.
    |
    */
    'enabled' => (bool) env('CRON_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Routes
    |--------------------------------------------------------------------------
    |
    | Administration API, served under `prefix` (/api/cron/jobs: pg_cron is
    | driven through SQL, here through /cron/jobs). `middleware` wraps every
    | route, `auth_middleware` is added on top: every route needs a signed-in
    | administrator (see `admin_roles`).
    |
    */
    'routes' => [
        'enabled' => true,
        'prefix' => env('CRON_PREFIX', 'api/cron'),
        'middleware' => ['api', 'feature:cron'],
        'auth_middleware' => ['auth:sanctum', 'user.is.blocked', 'verified', 'otp.verified'],
    ],

    /*
    |--------------------------------------------------------------------------
    | RLS extension point
    |--------------------------------------------------------------------------
    |
    | When `enabled`, `middleware` (the `rls` alias of packages/rls) is
    | appended to the routes: the queries then run under the caller's role
    | and the policies of cron_jobs / cron_job_runs (administrators only)
    | apply inside the request too. The package itself does not depend on
    | packages/rls.
    |
    */
    'rls' => [
        'enabled' => (bool) env('CRON_RLS', false),
        'middleware' => ['rls'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Administrators
    |--------------------------------------------------------------------------
    |
    | Roles (spatie/laravel-permission `hasAnyRole`) allowed to list, create,
    | change, delete and run the scheduled jobs. Another rule: bind your own
    | SupabaseLaravel\Cron\Contracts\AdminResolver.
    |
    */
    'admin_roles' => ['admin'],

    /*
    |--------------------------------------------------------------------------
    | Allow lists
    |--------------------------------------------------------------------------
    |
    | A scheduled job runs either an artisan command (`type` = command, the
    | `target` is the command name) or a job class (`type` = job, the `target`
    | is the class, built by the container with `arguments` as named
    | constructor parameters and dispatched synchronously). Only the entries
    | listed here may be scheduled: the API refuses anything else and the
    | runner checks again before executing, so a row written by hand cannot
    | run arbitrary code. pg_cron has no such list because it executes SQL
    | under the role of the scheduler; here the command is PHP, hence the
    | allow list.
    |
    */
    'allowed_commands' => [
        'model:prune',
        'queue:prune-failed',
        'queue:prune-batches',
        'cron:prune',
        'horizon:snapshot',
        'activitylog:clean',
        'supabase-storage:prune-uploads',
        'realtime:sync',
    ],

    // Job classes must be buildable by the container from `arguments` alone
    // (no User or model in the constructor): none of the application jobs
    // qualifies today, SimpleBackupJob takes its User.
    'allowed_jobs' => [],

    /*
    |--------------------------------------------------------------------------
    | Execution
    |--------------------------------------------------------------------------
    |
    | `queue`: the queue the scheduler dispatches each due job on (null = the
    | default queue). `schedule:run` only enqueues; the queue worker runs the
    | command, records the run and keeps the scheduler tick fast.
    | `timeout`: seconds a queued execution may run (the job's $timeout);
    | the per-job overlap lock expires `timeout` + 60 s later, so a worker
    | killed mid-run (timeout, OOM, redeploy) never leaves a job locked for
    | good. A run skipped because the previous one still holds the lock is
    | logged as a warning.
    | `timezone`: default timezone of the cron expressions (null = app.timezone).
    | `output_limit`: bytes of command output kept per run.
    | `retention_days`: runs older than this are removed by `cron:prune`.
    |
    */
    'queue' => env('CRON_QUEUE', 'cron'),
    'timeout' => (int) env('CRON_TIMEOUT', 3600),
    'timezone' => env('CRON_TIMEZONE'),
    'output_limit' => 65536,
    'retention_days' => (int) env('CRON_RETENTION_DAYS', 30),

];
