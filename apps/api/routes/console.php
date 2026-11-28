<?php

use App\Jobs\ProcessSendEmailToAllUsers;
use App\Services\Studio\PlatformFeatures;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Laravel\Telescope\TelescopeServiceProvider;

// Studio > Modules de la plateforme: a command of a brick that an administrator
// turned off is skipped (data stays). The check runs at every tick.
$brick = static fn (string $key): Closure => static fn (): bool => app(PlatformFeatures::class)->enabled($key);

// Every task carries onOneServer(): with several replicas of the image (each
// runs its own scheduler) a task starts once per tick, on the replica that
// takes the lock first. The lock lives in the default cache store, which must
// be shared by the replicas (redis or database; not file or array).

Artisan::command('inspire', function () {
    /** @var ClosureCommand $this */
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule::job(new ProcessSendEmailToAllUsers)->everyMinute();
// Schedule::job(new ProcessSendEmailToAllUsers)->{config('scheduling.send_email_to_all_users', 'everyMinute')}();
// Telescope is not auto-discovered (composer.json dont-discover) and is only
// registered locally: in production the command does not exist and the daily
// run failed with 'There are no commands defined in the "telescope" namespace'.
if (app()->providerIsLoaded(TelescopeServiceProvider::class)) {
    Schedule::command('telescope:prune --hours=48')->daily()->onOneServer();
}

// packages/storage: objects of the buckets listed in
// supabase-storage.links.pruned_buckets that no entity links any more
// (users.photo replaced or cleared, upload never attached) are removed
// after supabase-storage.links.orphan_ttl_hours.
Schedule::command('storage:prune-orphans')->hourly()->onOneServer()->when($brick('storage'));
// Expired resumable (TUS) uploads and S3 multipart uploads never completed.
Schedule::command('supabase-storage:prune-uploads')->dailyAt('03:10')->onOneServer()->when($brick('storage'));
// OAuth server: expired codes and refresh tokens, dynamic clients never used
// (frees the registration cap).
Schedule::command('oauth:prune')->hourly()->withoutOverlapping()->onOneServer();
// Horizon metrics (throughput, runtime per job and per queue) are sampled by
// this snapshot; without it the Metrics tab stays empty. Redis only: the
// command needs the Horizon Redis store (tests and `sync` setups skip it).
Schedule::command('horizon:snapshot')->everyFiveMinutes()->onOneServer()
    ->when(fn (): bool => config('queue.default') === 'redis');

// The scheduled jobs of packages/cron (table cron_jobs, /api/cron) are
// registered by SupabaseLaravel\Cron\Scheduling\ScheduleRegistrar when the
// scheduler is resolved: nothing to declare here. Their run history is
// pruned daily (cron.retention_days).
Schedule::command('cron:prune')->dailyAt('03:30')->onOneServer()->when($brick('cron'));
// Scheduled backups (config/backup.php `schedule`): clean the old archives
// first (retention of config `cleanup`), then dump the database (and the
// files unless BACKUP_ONLY_DB) to the backup disk. Restoring: docs/RESTAURATION.md.
if ((bool) config('backup.schedule.enabled')) {
    Schedule::command('backup:clean')
        ->dailyAt((string) config('backup.schedule.clean_at', '01:30'))
        ->withoutOverlapping()
        ->onOneServer();
    Schedule::command('backup:run'.((bool) config('backup.schedule.only_db') ? ' --only-db' : ''))
        ->dailyAt((string) config('backup.schedule.run_at', '02:00'))
        ->withoutOverlapping(180)
        ->onOneServer()
        ->runInBackground();
}

Schedule::command('webhooks:prune')->dailyAt('03:00')->onOneServer()->when($brick('webhooks'));

// packages/realtime: messages sent from the database (realtime.send) older
// than the replay retention (realtime.broadcast.retention_days).
Schedule::command('realtime:prune-broadcasts')->dailyAt('03:20')->onOneServer()->when($brick('realtime'));

// Studio > Reports: the counters of the API traffic that the middleware
// RecordApiMetrics keeps in the cache go to studio_metric_buckets once a
// minute, and the buckets older than studio.reports.retention_days are purged.
Schedule::command('studio:metrics-flush')->everyMinute()->withoutOverlapping(5)->onOneServer()
    ->when($brick('metrics'));

// packages/sync: journal entries older than sync.retention_days (35) go; a
// client whose cursor is older is told to start again.
Schedule::command('sync:prune')->dailyAt('03:15')->onOneServer()->when($brick('sync'));

// Studio > Log drains: ships the buffered logs, activity and auth audit
// entries to the enabled drains (batch per drain, backoff after a failure),
// trims the buffer to studio.log_drains.buffer_max and purges what was shipped.
Schedule::command('logs:drain')->everyMinute()->withoutOverlapping(5)->onOneServer()
    ->when($brick('log_drains'));

// Studio > Alerts: evaluates the rules (metrics of the reports, database,
// backups, log drains), keeps their state and notifies the channels. The time
// of the last run is what /api/health reports as the scheduler.
Schedule::command('alerts:evaluate')->everyMinute()->withoutOverlapping(5)->onOneServer();

// Mobile money payments: asks the providers about the payments still pending
// (more than 2 minutes) and expires those past payments.ttl_minutes.
Schedule::command('payments:reconcile')->everyFiveMinutes()->withoutOverlapping(10)->onOneServer()
    ->when($brick('payments'));

// Studio > Branches: the database branches whose time is over are dropped
// (database and role). In registry mode, those of every project.
Schedule::command('branches:prune')->dailyAt((string) config('branches.prune_at', '04:10'))->withoutOverlapping()->onOneServer();

// Studio > SMS: the log of the text messages is kept studio.sms.retention_days (30).
Schedule::command('sms:prune')->dailyAt('03:45')->onOneServer();
