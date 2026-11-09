<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Http\Controllers;

use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use Illuminate\Support\Carbon;
use SupabaseLaravel\Cron\Http\Requests\ListCronJobRunsRequest;
use SupabaseLaravel\Cron\Http\Resources\CronJobRunResource;
use SupabaseLaravel\Cron\Models\CronJob;

/**
 * GET /cron/jobs/{job}/runs: the history of one job, newest first
 * (pg_cron `cron.job_run_details`).
 */
class CronJobRunController extends Controller
{
    public function index(ListCronJobRunsRequest $request, CronJob $job): AnonymousResourceCollection
    {
        $query = $job->runs()->getQuery()->orderByDesc('id');

        if (is_string($status = $request->validated('status'))) {
            $query->where('status', $status);
        }

        if (is_string($from = $request->validated('from'))) {
            $query->where('started_at', '>=', Carbon::parse($from));
        }

        if (is_string($to = $request->validated('to'))) {
            $query->where('started_at', '<=', Carbon::parse($to));
        }

        return CronJobRunResource::collection($query->paginate($request->perPage())->appends($request->query()));
    }
}
