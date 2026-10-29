<?php

declare(strict_types=1);

namespace App\Services\Jobs;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Imtigger\LaravelJobStatus\EventManagers\EventManager;

/**
 * imtigger/laravel-job-status listens to the same queue events to update
 * the row of a Trackable job, through the `mysql-job-status` connection it
 * was configured with (a MySQL connection on a PostgreSQL host, which
 * failed on every Trackable job). The history of every job, Trackable ones
 * included, is now written by App\Listeners\RecordJobHistory: the package
 * listeners are kept silent, its model stays the base of App\Models\JobStatus.
 */
final class NullJobStatusEventManager extends EventManager
{
    public function before(JobProcessing $event): void {}

    public function after(JobProcessed $event): void {}

    public function failing(JobFailed $event): void {}

    public function exceptionOccurred(JobExceptionOccurred $event): void {}
}
