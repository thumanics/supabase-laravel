<?php

declare(strict_types=1);

namespace App\Actions\Jobs;

use App\Models\JobStatus;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Queue\Failed\FailedJobProviderInterface;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Pushes a failed job back onto its queue, what `php artisan queue:retry
 * {uuid}` (and the Horizon "retry" button) does. Only a job whose history
 * row is `failed` AND that is still in `failed_jobs` can be retried: the
 * payload to replay lives there, job_statuses only keeps a summary.
 */
final class RetryFailedJob
{
    public function __construct(
        private readonly FailedJobProviderInterface $failed,
        private readonly Kernel $artisan,
    ) {}

    /**
     * @throws ConflictHttpException when the job is not failed or no longer in failed_jobs
     */
    public function handle(JobStatus $job): JobStatus
    {
        if ($job->status !== JobStatus::STATUS_FAILED || $job->uuid === null) {
            throw new ConflictHttpException('Only a failed job can be retried.');
        }

        if ($this->failed->find($job->uuid) === null) {
            throw new ConflictHttpException('This job is no longer in failed_jobs (pruned, flushed or already retried).');
        }

        $this->artisan->call('queue:retry', ['id' => [$job->uuid]]);

        return $job->refresh();
    }
}
