<?php

use App\Jobs\ProcessSendEmailToAllUsers;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Laravel\Telescope\TelescopeServiceProvider;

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
    Schedule::command('telescope:prune --hours=48')->daily();
}

// packages/storage: objects of the buckets listed in
// supabase-storage.links.pruned_buckets that no entity links any more
// (users.photo replaced or cleared, upload never attached) are removed
// after supabase-storage.links.orphan_ttl_hours.
Schedule::command('storage:prune-orphans')->hourly();
// Horizon metrics (throughput, runtime per job and per queue) are sampled by
// this snapshot; without it the Metrics tab stays empty. Redis only: the
// command needs the Horizon Redis store (tests and `sync` setups skip it).
Schedule::command('horizon:snapshot')->everyFiveMinutes()
    ->when(fn (): bool => config('queue.default') === 'redis');

// The scheduled jobs of packages/cron (table cron_jobs, /api/cron) are
// registered by SupabaseLaravel\Cron\Scheduling\ScheduleRegistrar when the
// scheduler is resolved: nothing to declare here. Their run history is
// pruned daily (cron.retention_days).
Schedule::command('cron:prune')->dailyAt('03:30');
