<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\Jobs\FilterJobHistory;
use App\Actions\Jobs\RetryFailedJob;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ListJobHistoryRequest;
use App\Http\Resources\JobStatusResource;
use App\Models\JobStatus;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * /api/admin/jobs: the history of every queued job (job_statuses, written
 * by App\Listeners\RecordJobHistory), administrators only (route group
 * `role:admin` + ListJobHistoryRequest).
 */
class JobHistoryController extends Controller
{
    public function index(ListJobHistoryRequest $request, FilterJobHistory $filter): AnonymousResourceCollection
    {
        $page = $filter->paginate($request->validated(), $request->perPage());

        return JobStatusResource::collection($page->appends($request->query()));
    }

    public function show(ListJobHistoryRequest $request, JobStatus $job): JobStatusResource
    {
        return new JobStatusResource($job->load('user:id,first_name,last_name,email'));
    }

    /**
     * POST /api/admin/jobs/{job}/retry: pushes a failed job back onto its
     * queue (`queue:retry`); 409 when it is not failed or no longer in
     * failed_jobs.
     */
    public function retry(ListJobHistoryRequest $request, JobStatus $job, RetryFailedJob $retry): JsonResponse
    {
        $job = $retry->handle($job);

        return (new JobStatusResource($job->load('user:id,first_name,last_name,email')))
            ->response()
            ->setStatusCode(202);
    }
}
