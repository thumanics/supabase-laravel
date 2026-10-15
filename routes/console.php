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

// Schedule::command('app:create-user')->everyMinute();
// Schedule::job(new ProcessSendEmailToAllUsers)->everyMinute();
// Schedule::command('app:create-user')->{config('scheduling.create_user', 'everyMinute')}();
// Schedule::job(new ProcessSendEmailToAllUsers)->{config('scheduling.send_email_to_all_users', 'everyMinute')}();
// Telescope is not auto-discovered (composer.json dont-discover) and is only
// registered locally: in production the command does not exist and the daily
// run failed with 'There are no commands defined in the "telescope" namespace'.
if (app()->providerIsLoaded(TelescopeServiceProvider::class)) {
    Schedule::command('telescope:prune --hours=48')->daily();
}
