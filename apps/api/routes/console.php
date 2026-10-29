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
