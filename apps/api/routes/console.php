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

// Scheduled backups (config/backup.php `schedule`): clean the old archives
// first (retention of config `cleanup`), then dump the database (and the
// files unless BACKUP_ONLY_DB) to the backup disk. Restoring: docs/RESTAURATION.md.
if ((bool) config('backup.schedule.enabled')) {
    Schedule::command('backup:clean')
        ->dailyAt((string) config('backup.schedule.clean_at', '01:30'))
        ->withoutOverlapping();
    Schedule::command('backup:run'.((bool) config('backup.schedule.only_db') ? ' --only-db' : ''))
        ->dailyAt((string) config('backup.schedule.run_at', '02:00'))
        ->withoutOverlapping(180)
        ->runInBackground();
}

Schedule::command('webhooks:prune')->dailyAt('03:00');
