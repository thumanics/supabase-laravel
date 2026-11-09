<?php

declare(strict_types=1);

namespace SupabaseLaravel\Cron\Actions;

use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Carbon;
use SupabaseLaravel\Cron\Models\CronJob;
use SupabaseLaravel\Cron\Models\CronJobRun;
use SupabaseLaravel\Cron\Support\AllowList;
use SupabaseLaravel\Cron\Support\CronSchedule;
use SupabaseLaravel\Cron\Support\JobArguments;
use Symfony\Component\Console\Output\BufferedOutput;
use Throwable;

/**
 * Executes one scheduled job and records the run (pg_cron
 * `cron.job_run_details`: status, return_message, start_time, end_time).
 *
 * The allow list and the shape of the arguments (Support\JobArguments) are
 * checked again right before running: a row written outside the API (SQL,
 * a stale config) never runs anything else, nor with anything else. A
 * failure is recorded, never rethrown: the scheduler and the queue worker
 * keep going.
 */
final class RunCronJob
{
    public function __construct(
        private readonly AllowList $allowList,
        private readonly Container $container,
        private readonly ConsoleKernel $console,
        private readonly BusDispatcher $bus,
        private readonly ConnectionResolverInterface $connections,
        private readonly Repository $config,
    ) {}

    public function run(CronJob $job, string $trigger = CronJobRun::TRIGGER_SCHEDULE): CronJobRun
    {
        $startedAt = Carbon::now();
        $run = $this->connections->connection()->transaction(fn (): CronJobRun => $job->runs()->create([
            'status' => CronJobRun::STATUS_RUNNING,
            'trigger' => $trigger,
            'started_at' => $startedAt,
        ]));

        $output = null;
        $error = null;
        $exitCode = null;

        try {
            if (! $this->allowList->allows($job->type, $job->target)) {
                throw new \RuntimeException("The {$job->type} \"{$job->target}\" is not in the cron allow list");
            }

            $violations = JobArguments::violations($job->arguments);

            if ($violations !== []) {
                throw new \RuntimeException('Invalid arguments: '.implode(' ', $violations));
            }

            if ($job->type === CronJob::TYPE_COMMAND) {
                [$exitCode, $output] = $this->runCommand($job);
            } else {
                $this->runJob($job);
                $exitCode = 0;
            }
        } catch (Throwable $exception) {
            $error = get_class($exception).': '.$exception->getMessage();
            $exitCode = 1;
        }

        $finishedAt = Carbon::now();
        $status = $error === null && $exitCode === 0 ? CronJobRun::STATUS_SUCCEEDED : CronJobRun::STATUS_FAILED;
        $output = $this->truncate($output);

        $this->connections->connection()->transaction(function () use ($run, $job, $status, $finishedAt, $startedAt, $exitCode, $output, $error): void {
            $run->forceFill([
                'status' => $status,
                'finished_at' => $finishedAt,
                'duration_ms' => max(0, (int) $startedAt->diffInMilliseconds($finishedAt)),
                'exit_code' => $exitCode,
                'output' => $output,
                'error' => $this->truncate($error),
            ])->save();

            $job->forceFill([
                'last_run_at' => $startedAt,
                'last_status' => $status,
                'last_output' => $error ?? $output,
                'next_run_at' => $job->active ? CronSchedule::nextRun($job->schedule, $job->timezone, $finishedAt) : null,
            ])->save();
        });

        return $run;
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function runCommand(CronJob $job): array
    {
        $buffer = new BufferedOutput;
        $exitCode = $this->console->call($job->target, $job->argumentList(), $buffer);

        return [$exitCode, $buffer->fetch()];
    }

    /**
     * The job class is built by the container (its `arguments` as named
     * constructor parameters) and run synchronously, so its outcome is the
     * outcome of this run.
     */
    private function runJob(CronJob $job): void
    {
        $instance = $this->container->make($job->target, $job->argumentList());

        $this->bus->dispatchSync($instance);
    }

    private function truncate(?string $text): ?string
    {
        if ($text === null) {
            return null;
        }

        $limit = max(256, (int) $this->config->get('cron.output_limit', 65536));

        return strlen($text) > $limit ? substr($text, 0, $limit)."\n[truncated]" : $text;
    }
}
