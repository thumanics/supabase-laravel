<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Scheduling;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Builder as SchemaBuilder;
use Psr\Log\LoggerInterface;
use SupabaseLaravel\Cron\Jobs\ExecuteCronJob;
use SupabaseLaravel\Cron\Models\CronJob;
use SupabaseLaravel\Cron\Support\AllowList;
use SupabaseLaravel\Cron\Support\CronSchedule;

/**
 * Reads the active rows of `cron_jobs` and registers each one in the
 * Laravel scheduler, the way pg_cron reads `cron.job` on every tick: a row
 * added, changed or deactivated through the API is honoured by the next
 * `schedule:run` without any deploy. Each due job is enqueued
 * (ExecuteCronJob), so the scheduler tick stays short and the run is
 * recorded by the queue worker.
 */
final class ScheduleRegistrar
{
    public function __construct(
        private readonly Repository $config,
        private readonly SchemaBuilder $schema,
        private readonly AllowList $allowList,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * @return int number of jobs registered
     */
    public function register(Schedule $schedule): int
    {
        if (! (bool) $this->config->get('cron.enabled', true)) {
            return 0;
        }

        try {
            if (! $this->schema->hasTable('cron_jobs')) {
                return 0;
            }

            $jobs = CronJob::query()->where('active', true)->orderBy('id')->get();
        } catch (QueryException $exception) {
            $this->logger->warning('cron: scheduled jobs not registered, the table could not be read', ['error' => $exception->getMessage()]);

            return 0;
        }

        $count = 0;

        foreach ($jobs as $job) {
            if ($this->registerJob($schedule, $job)) {
                $count++;
            }
        }

        return $count;
    }

    private function registerJob(Schedule $schedule, CronJob $job): bool
    {
        if (! CronSchedule::isValid($job->schedule)) {
            $this->logger->warning("cron: job \"{$job->name}\" skipped, invalid expression", ['schedule' => $job->schedule]);

            return false;
        }

        if (! $this->allowList->allows($job->type, $job->target)) {
            $this->logger->warning("cron: job \"{$job->name}\" skipped, {$job->type} \"{$job->target}\" is not allowed");

            return false;
        }

        $queue = $this->config->get('cron.queue');
        $timezone = $job->timezone ?: ($this->config->get('cron.timezone') ?: null);

        $event = $schedule->job(new ExecuteCronJob($job->id), is_string($queue) && $queue !== '' ? $queue : null)
            ->cron($job->schedule)
            ->name("cron:{$job->name} ({$job->type} {$job->target})");

        if (is_string($timezone) && $timezone !== '') {
            $event->timezone($timezone);
        }

        return true;
    }
}
