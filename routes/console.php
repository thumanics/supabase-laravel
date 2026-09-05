<?php

use App\Jobs\ProcessSendEmailToAllUsers;
use Illuminate\Foundation\Console\ClosureCommand;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    /** @var ClosureCommand $this */
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Schedule::command('app:create-user')->everyMinute();
// Schedule::job(new ProcessSendEmailToAllUsers)->everyMinute();
// Schedule::command('app:create-user')->{config('scheduling.create_user', 'everyMinute')}();
// Schedule::job(new ProcessSendEmailToAllUsers)->{config('scheduling.send_email_to_all_users', 'everyMinute')}();
Schedule::command('telescope:prune --hours=48')->daily();

// Lot 3: the nightly alert pass. The frequency is config-driven like the
// examples above (config/scheduling.php, `daily` unless overridden), and
// `withoutOverlapping()` keeps a long pass on a large fund from being started
// twice — the evaluator is idempotent, but two concurrent passes would race on
// the same rows for nothing.
Schedule::command('assets:evaluate-alerts')
    ->{config('scheduling.evaluate_asset_alerts', 'daily')}()
    ->withoutOverlapping();
