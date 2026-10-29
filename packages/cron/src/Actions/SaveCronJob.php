<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\ConnectionResolverInterface;
use SupabaseLaravel\Cron\Data\CronJobData;
use SupabaseLaravel\Cron\Exceptions\CronException;
use SupabaseLaravel\Cron\Models\CronJob;
use SupabaseLaravel\Cron\Support\AllowList;
use SupabaseLaravel\Cron\Support\CronSchedule;

/**
 * Creates or updates a scheduled job (pg_cron `cron.schedule()` /
 * `cron.alter_job()`): the allow list is checked again here, and the next
 * run is computed from the expression.
 */
final class SaveCronJob
{
    public function __construct(
        private readonly AllowList $allowList,
        private readonly ConnectionResolverInterface $connections,
    ) {}

    public function create(CronJobData $data, ?Authenticatable $author): CronJob
    {
        $job = new CronJob;
        $job->fill($data->attributes());
        $job->active = $data->active ?? true;
        $job->created_by = $this->authorId($author);

        return $this->persist($job);
    }

    public function update(CronJob $job, CronJobData $data): CronJob
    {
        $job->fill($data->attributes());

        return $this->persist($job);
    }

    private function persist(CronJob $job): CronJob
    {
        if (! $this->allowList->allows($job->type, $job->target)) {
            throw CronException::notAllowed($job->type, $job->target);
        }

        $job->next_run_at = $job->active ? CronSchedule::nextRun($job->schedule, $job->timezone) : null;

        $this->connections->connection()->transaction(function () use ($job): void {
            $job->save();
        });

        return $job;
    }

    private function authorId(?Authenticatable $author): ?int
    {
        $id = $author?->getAuthIdentifier();

        return is_int($id) || (is_string($id) && ctype_digit($id)) ? (int) $id : null;
    }
}
