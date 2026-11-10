<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Http\Controllers;

use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Routing\Controller;
use SupabaseLaravel\Cron\Actions\SaveCronJob;
use SupabaseLaravel\Cron\Exceptions\CronException;
use SupabaseLaravel\Cron\Http\Requests\AdminCronRequest;
use SupabaseLaravel\Cron\Http\Requests\ListCronJobsRequest;
use SupabaseLaravel\Cron\Http\Requests\PreviewScheduleRequest;
use SupabaseLaravel\Cron\Http\Requests\SaveCronJobRequest;
use SupabaseLaravel\Cron\Http\Resources\CronJobResource;
use SupabaseLaravel\Cron\Jobs\ExecuteCronJob;
use SupabaseLaravel\Cron\Models\CronJob;
use SupabaseLaravel\Cron\Models\CronJobRun;
use SupabaseLaravel\Cron\Support\AllowList;
use SupabaseLaravel\Cron\Support\CronSchedule;

/**
 * /cron/jobs: the administration of the scheduled jobs, what pg_cron
 * exposes as `cron.schedule()`, `cron.alter_job()` and `cron.unschedule()`
 * (https://supabase.com/docs/guides/cron). Administrators only (Form
 * Requests).
 */
class CronJobController extends Controller
{
    public function __construct(
        private readonly SaveCronJob $save,
        private readonly ConnectionResolverInterface $connections,
        private readonly BusDispatcher $bus,
        private readonly Repository $config,
    ) {}

    public function index(ListCronJobsRequest $request): AnonymousResourceCollection
    {
        $query = CronJob::query()->orderBy('name');

        if ($request->has('active')) {
            $query->where('active', $request->boolean('active'));
        }

        if (is_string($type = $request->validated('type'))) {
            $query->where('type', $type);
        }

        if (is_string($status = $request->validated('last_status'))) {
            $query->where('last_status', $status);
        }

        if (is_string($search = $request->validated('search')) && $search !== '') {
            $like = '%'.addcslashes($search, '%_\\').'%';
            $query->where(fn ($q) => $q->where('name', 'ilike', $like)->orWhere('target', 'ilike', $like));
        }

        return CronJobResource::collection($query->paginate($request->perPage())->appends($request->query()));
    }

    public function store(SaveCronJobRequest $request): JsonResponse
    {
        $job = $this->save->create($request->cronJobData(), $request->user());

        return (new CronJobResource($job))->response()->setStatusCode(201);
    }

    public function show(AdminCronRequest $request, CronJob $job): CronJobResource
    {
        return new CronJobResource($job);
    }

    public function update(SaveCronJobRequest $request, CronJob $job): CronJobResource
    {
        return new CronJobResource($this->save->update($job, $request->cronJobData()));
    }

    public function destroy(AdminCronRequest $request, CronJob $job): JsonResponse
    {
        $this->connections->connection()->transaction(fn () => $job->delete());

        return response()->json(['message' => 'Scheduled job deleted']);
    }

    /**
     * Run now, outside the schedule: the execution is queued (the worker
     * records the run), the answer is 202 with the job as it is.
     */
    public function run(AdminCronRequest $request, CronJob $job): JsonResponse
    {
        if (! (bool) $this->config->get('cron.enabled', true)) {
            throw CronException::disabled();
        }

        $execution = new ExecuteCronJob($job->id, CronJobRun::TRIGGER_MANUAL);
        $queue = $this->config->get('cron.queue');

        if (is_string($queue) && $queue !== '') {
            $execution->onQueue($queue);
        }

        $this->bus->dispatch($execution);

        return (new CronJobResource($job->refresh()))->response()->setStatusCode(202);
    }

    /**
     * POST /cron/preview: the next runs of a cron expression, so the form
     * can show what "30 2 * * 1-5" means before the job is saved (the
     * Supabase dashboard explains the schedule next to its field,
     * https://supabase.com/docs/guides/cron/quickstart). Nothing is stored.
     */
    public function preview(PreviewScheduleRequest $request): JsonResponse
    {
        $timezone = $request->timezone();
        $runs = CronSchedule::nextRuns($request->schedule(), $timezone, $request->count());

        return response()->json(['data' => [
            'schedule' => $request->schedule(),
            'timezone' => $timezone ?? CronSchedule::defaultTimezone(),
            'next_runs' => array_map(static fn ($run): string => $run->toIso8601String(), $runs),
        ]]);
    }

    public function allowList(AdminCronRequest $request, AllowList $allowList): JsonResponse
    {
        return response()->json(['commands' => $allowList->commands(), 'jobs' => $allowList->jobs()]);
    }
}
