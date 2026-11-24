<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\PlatformProject;
use App\Platform\Provisioning\ProjectCommand;
use App\Projects\ConsoleProject;
use App\Projects\Project;
use App\Projects\ProjectContext;
use Illuminate\Process\FakeInvokedProcess;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Symfony\Component\Process\PhpExecutableFinder;
use Throwable;

/**
 * The scheduler tick of an installation that hosts several projects: to run
 * every minute in place of `schedule:run`.
 *
 * Single mode: it is `schedule:run`, nothing else.
 *
 * Registry mode: one `schedule:run` process per ACTIVE project, started with
 * PROJECT_REF so the whole process, and every command it starts, runs inside
 * that project (its database, cache prefix, settings, `cron_jobs`). A
 * suspended, deleted or unfinished project is skipped. At most
 * PROJECTS_SCHEDULE_CONCURRENCY processes run at once, and one that is not
 * done after PROJECTS_SCHEDULE_TIMEOUT seconds (55) is stopped and reported.
 * Once an hour it also purges the deleted projects whose retention is over.
 */
class ProjectsScheduleRun extends ProjectCommand
{
    protected $signature = 'projects:schedule-run';

    protected $description = 'Run the scheduled tasks of every active project, each in its own context';

    public function handle(ProjectContext $context): int
    {
        if (! $context->isRegistry()) {
            return $this->call('schedule:run');
        }

        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        $exit = self::SUCCESS;

        if (now()->minute === 0 && $this->call('projects:purge') !== self::SUCCESS) {
            $exit = self::FAILURE;
        }

        // Daily work of the platform itself, run once the tick of every
        // project is over: a long backup never delays the projects.
        $daily = [];

        foreach (['projects:collect-usage' => 'projects.usage.at', 'projects:backup' => 'projects.backup.at'] as $task => $setting) {
            if (now()->format('H:i') === trim((string) config($setting))) {
                $daily[] = $task;
            }
        }

        $refs = PlatformProject::query()->where('status', Project::STATUS_ACTIVE)->orderBy('id')->pluck('ref')->all();
        $command = [(new PhpExecutableFinder)->find(false) ?: 'php', base_path('artisan'), 'schedule:run'];
        $concurrency = max(1, (int) config('projects.schedule.concurrency', 4));

        $timeout = max(1, (int) config('projects.schedule.timeout', 55));
        /** @var array<string, array{process: InvokedProcess|FakeInvokedProcess, deadline: Carbon}> $running */
        $running = [];

        // A sliding window: the next project starts as soon as one is done,
        // so a slow project holds one slot, never the projects behind it.
        while ($refs !== [] || $running !== []) {
            while ($refs !== [] && count($running) < $concurrency) {
                $ref = (string) array_shift($refs);

                try {
                    $process = Process::path(base_path())
                        ->env([ConsoleProject::VARIABLE => $ref])
                        ->forever()
                        ->start($command);
                } catch (Throwable $e) {
                    $exit = self::FAILURE;
                    $this->error("Project {$ref}: schedule:run could not be started (".class_basename($e).').');

                    continue;
                }

                $running[$ref] = ['process' => $process, 'deadline' => Carbon::now()->addSeconds($timeout)];
            }

            foreach ($running as $ref => $entry) {
                if (! $entry['process']->running()) {
                    unset($running[$ref]);
                    $result = $entry['process']->wait();

                    if ($result->successful()) {
                        $this->line("Project {$ref}: schedule run.");

                        continue;
                    }

                    $exit = self::FAILURE;
                    $this->error("Project {$ref}: schedule:run ended with exit code ".$result->exitCode().'.');

                    continue;
                }

                if (Carbon::now()->greaterThanOrEqualTo($entry['deadline'])) {
                    unset($running[$ref]);
                    $entry['process']->stop(5);
                    $exit = self::FAILURE;
                    $this->error("Project {$ref}: schedule:run stopped after {$timeout} seconds.");
                }
            }

            if ($running !== []) {
                Sleep::usleep(100_000);
            }
        }

        foreach ($daily as $task) {
            if ($this->call($task, ['--all' => true]) !== self::SUCCESS) {
                $exit = self::FAILURE;
            }
        }

        return $exit;
    }
}
