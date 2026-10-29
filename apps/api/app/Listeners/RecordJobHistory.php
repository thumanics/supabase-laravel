<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Services\Jobs\JobHistoryRecorder;
use Illuminate\Events\Dispatcher;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Queue events → job_statuses history (JobHistoryRecorder). A failure of
 * the history must never fail the job: it is logged and swallowed.
 */
final class RecordJobHistory
{
    public function __construct(private readonly JobHistoryRecorder $recorder) {}

    /**
     * @return array<class-string, string>
     */
    public function subscribe(Dispatcher $events): array
    {
        return [
            JobQueued::class => 'onQueued',
            JobProcessing::class => 'onProcessing',
            JobProcessed::class => 'onProcessed',
            JobExceptionOccurred::class => 'onExceptionOccurred',
            JobFailed::class => 'onFailed',
        ];
    }

    public function onQueued(JobQueued $event): void
    {
        $this->guard(fn () => $this->recorder->queued($event));
    }

    public function onProcessing(JobProcessing $event): void
    {
        $this->guard(fn () => $this->recorder->processing($event));
    }

    public function onProcessed(JobProcessed $event): void
    {
        $this->guard(fn () => $this->recorder->processed($event));
    }

    public function onExceptionOccurred(JobExceptionOccurred $event): void
    {
        $this->guard(fn () => $this->recorder->exceptionOccurred($event));
    }

    public function onFailed(JobFailed $event): void
    {
        $this->guard(fn () => $this->recorder->failed($event));
    }

    private function guard(callable $record): void
    {
        try {
            $record();
        } catch (Throwable $exception) {
            Log::warning('Job history not recorded: '.$exception->getMessage(), ['exception' => $exception]);
        }
    }
}
