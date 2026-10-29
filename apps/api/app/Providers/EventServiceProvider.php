<?php

namespace App\Providers;

use App\Listeners\RecordJobHistory;
use App\Services\Jobs\JobHistoryRecorder;
use Illuminate\Foundation\Support\Providers\EventServiceProvider as ServiceProvider;

class EventServiceProvider extends ServiceProvider
{
    /**
     * Queue events → job_statuses history of every job.
     *
     * @var list<class-string>
     */
    protected $subscribe = [
        RecordJobHistory::class,
    ];

    public function register(): void
    {
        parent::register();

        // One recorder per worker process: it keeps the processing start of
        // each job (uuid → microtime) between JobProcessing and JobProcessed,
        // which a fresh instance per event would lose (duration_ms null).
        $this->app->singleton(JobHistoryRecorder::class);
    }
}
