<?php

use Illuminate\Support\Facades\Route;
use SupabaseLaravel\Cron\Http\Controllers\CronJobController;
use SupabaseLaravel\Cron\Http\Controllers\CronJobRunController;

/*
| Administration of the scheduled jobs (pg_cron equivalent). Every route
| needs a signed-in administrator: the Form Requests refuse anybody else.
*/

$config = config('cron.routes');
$authMiddleware = (array) $config['auth_middleware'];

if ((bool) config('cron.rls.enabled')) {
    $authMiddleware = array_merge($authMiddleware, (array) config('cron.rls.middleware'));
}

Route::prefix((string) $config['prefix'])
    ->middleware(array_merge((array) $config['middleware'], $authMiddleware))
    ->name('cron.')
    ->group(function (): void {
        Route::get('allow-list', [CronJobController::class, 'allowList'])->name('allow-list');
        Route::post('preview', [CronJobController::class, 'preview'])->name('preview');
        Route::get('jobs', [CronJobController::class, 'index'])->name('jobs.index');
        Route::post('jobs', [CronJobController::class, 'store'])->name('jobs.store');
        Route::get('jobs/{job}', [CronJobController::class, 'show'])->whereNumber('job')->name('jobs.show');
        Route::match(['put', 'patch'], 'jobs/{job}', [CronJobController::class, 'update'])->whereNumber('job')->name('jobs.update');
        Route::delete('jobs/{job}', [CronJobController::class, 'destroy'])->whereNumber('job')->name('jobs.destroy');
        Route::post('jobs/{job}/run', [CronJobController::class, 'run'])->whereNumber('job')->name('jobs.run');
        Route::get('jobs/{job}/runs', [CronJobRunController::class, 'index'])->whereNumber('job')->name('jobs.runs');
    });
