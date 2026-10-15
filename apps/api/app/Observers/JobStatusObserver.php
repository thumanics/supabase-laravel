<?php

namespace App\Observers;

use App\Models\JobStatus as AppJobStatus;
use App\Models\User;
use App\Notifications\JobStatusUpdatedNotification;
use Imtigger\LaravelJobStatus\JobStatus;

/**
 * Pushes a websocket notification to the job owner on every JobStatus create
 * or update. Complements the Trackable trait (which already notifies on
 * `progress_now` / `status` changes from the Trackable-using job itself) by
 * catching updates done directly on the model, e.g. cross-job progress bumps
 * performed via `->update(['progress_now' => …])` on another job's row.
 *
 * Without this observer, those inter-job progress updates never reach the
 * frontend and the live progress bar appears frozen between "queued" and
 * "finished".
 */
class JobStatusObserver
{
    public function created(JobStatus $jobStatus): void
    {
        $this->broadcast($jobStatus);
    }

    public function updated(JobStatus $jobStatus): void
    {
        $this->broadcast($jobStatus);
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
