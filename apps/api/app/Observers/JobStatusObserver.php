<?php

namespace App\Observers;

use App\Models\JobStatus as AppJobStatus;
use App\Models\User;
use App\Notifications\JobStatusUpdatedNotification;
use Imtigger\LaravelJobStatus\JobStatus;

/**
 * Pushes the owner's live job list (websocket) on the transitions the
 * frontend needs, and on those only:
 *
 * - created: the job enters the list (a Trackable job's own row, or the
 *   row App\Services\Jobs\JobHistoryRecorder writes when the job is queued);
 * - updated to a terminal status (finished, failed): the job leaves it;
 * - updated with a new `progress_now`: cross-job progress bumps done
 *   directly on another job's row (`->update(['progress_now' => …])`),
 *   which the Trackable trait cannot see.
 *
 * Every other save stays silent: the recorder saves each job three times
 * (queued, executing, finished) and the queued -> executing step, or a
 * duration / attempts update, is not worth a push. The Trackable trait
 * notifies the status changes it makes itself (App\Traits\Trackable).
 */
class JobStatusObserver
{
    private const TERMINAL = [AppJobStatus::STATUS_FINISHED, AppJobStatus::STATUS_FAILED];

    public function created(JobStatus $jobStatus): void
    {
        $this->broadcast($jobStatus);
    }

    public function updated(JobStatus $jobStatus): void
    {
        if ($this->isUsefulTransition($jobStatus)) {
            $this->broadcast($jobStatus);
        }
    }

    private function isUsefulTransition(JobStatus $jobStatus): bool
    {
        if ($jobStatus->wasChanged('progress_now')) {
            return true;
        }

        return $jobStatus->wasChanged('status') && in_array($jobStatus->status, self::TERMINAL, true);
    }

    private function broadcast(JobStatus $jobStatus): void
    {
        $userId = $jobStatus->user_id ?? ($jobStatus->input['user_id'] ?? null);
        if (! $userId) {
            return;
        }

        $user = User::find($userId);
        if (! $user) {
            return;
        }

        $activeJobs = AppJobStatus::query()
            ->where('user_id', $user->id)
            ->whereIn('status', ['queued', 'executing'])
            ->latest()
            ->get();

        $user->notify(new JobStatusUpdatedNotification($activeJobs, $user));
    }
}
