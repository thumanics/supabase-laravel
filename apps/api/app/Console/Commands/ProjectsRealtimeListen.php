<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\PlatformProject;
use App\Platform\Provisioning\ProjectCommand;
use App\Projects\ConsoleProject;
use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use Illuminate\Process\FakeInvokedProcess;
use Illuminate\Process\InvokedProcess;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use SupabaseLaravel\Realtime\Listener\NotificationListener;
use Symfony\Component\Process\PhpExecutableFinder;
use Throwable;

/**
 * The realtime listener of every project: run it under a supervisor in place
 * of `realtime:listen`.
 *
 * Single mode: this is `realtime:listen`, same options.
 *
 * Registry mode: one `realtime:listen` process per ACTIVE project, started
 * with PROJECT_REF, so each one listens to the database of its project and
 * broadcasts with the settings, the tenant and the secret of that project
 * only. The list of the projects is read again every
 * `projects.realtime.refresh` seconds: the listener of a new project is
 * started, the one of a project that is no longer active is stopped, one
 * that died is started again. With --drain, the pending changes of each
 * active project are broadcast inside that project, then the command exits.
 */
class ProjectsRealtimeListen extends ProjectCommand
{
    protected $signature = 'projects:realtime-listen
        {--drain : Broadcast the pending changes of every active project and exit}
        {--timeout=0 : Seconds before the command stops its listeners and exits (0 = never)}
        {--interval= : Seconds between two drains when no NOTIFY arrives}';

    protected $description = 'Broadcast the database changes of every active project, each in its own context';

    public function handle(ProjectContext $context, ProjectRegistry $registry): int
    {
        if (! $context->isRegistry()) {
            return $this->call('realtime:listen', array_filter([
                '--drain' => (bool) $this->option('drain'),
                '--timeout' => $this->option('timeout'),
                '--interval' => $this->option('interval'),
            ], static fn (mixed $value): bool => $value !== null && $value !== false));
        }

        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        return (bool) $this->option('drain') ? $this->drain($context, $registry) : $this->supervise();
    }

    private function drain(ProjectContext $context, ProjectRegistry $registry): int
    {
        $exit = self::SUCCESS;

        foreach (PlatformProject::query()->where('status', Project::STATUS_ACTIVE)->orderBy('id')->get() as $record) {
            try {
                $count = $context->run($registry->toProject($record), fn (): int => app(NotificationListener::class)->drain());
                $this->line("Project {$record->ref}: {$count} change(s) broadcast.");
            } catch (Throwable $e) {
                $exit = self::FAILURE;
                report($e);
                $this->error("Project {$record->ref}: the changes could not be broadcast (".class_basename($e).').');
            }
        }

        return $exit;
    }

    private function supervise(): int
    {
        $timeout = max(0, (int) $this->option('timeout'));
        $deadline = $timeout > 0 ? now()->getTimestamp() + $timeout : null;
        $refresh = max(1, (int) config('projects.realtime.refresh', 30));
        $command = [(new PhpExecutableFinder)->find(false) ?: 'php', base_path('artisan'), 'realtime:listen'];

        if (is_numeric($this->option('interval'))) {
            $command[] = '--interval='.(int) $this->option('interval');
        }

        /** @var array<string, InvokedProcess|FakeInvokedProcess> $running */
        $running = [];
        $checkedAt = 0;

        try {
            while ($deadline === null || now()->getTimestamp() < $deadline) {
                if (now()->getTimestamp() - $checkedAt >= $refresh) {
                    $checkedAt = now()->getTimestamp();
                    $running = $this->reconcile($running, $command);
                }

                Sleep::usleep(500_000);
            }
        } finally {
            foreach ($running as $process) {
                $process->stop(5);
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, InvokedProcess|FakeInvokedProcess>  $running
     * @param  list<string>  $command
     * @return array<string, InvokedProcess|FakeInvokedProcess>
     */
    private function reconcile(array $running, array $command): array
    {
        try {
            $active = PlatformProject::query()->where('status', Project::STATUS_ACTIVE)->orderBy('id')->pluck('ref')->all();
        } catch (Throwable $e) {
            // The registry cannot be read: the listeners that run keep running.
            report($e);

            return $running;
        }

        foreach ($running as $ref => $process) {
            if (! in_array($ref, $active, true)) {
                $process->stop(5);
                unset($running[$ref]);
                $this->line("Project {$ref}: listener stopped (the project is no longer active).");
            } elseif (! $process->running()) {
                unset($running[$ref]);
                $this->warn("Project {$ref}: listener ended, starting it again.");
            }
        }

        foreach ($active as $ref) {
            $ref = (string) $ref;

            if (isset($running[$ref])) {
                continue;
            }

            try {
                $running[$ref] = Process::path(base_path())
                    ->env([ConsoleProject::VARIABLE => $ref])
                    ->forever()
                    ->start($command);
                $this->line("Project {$ref}: listener started.");
            } catch (Throwable $e) {
                $this->error("Project {$ref}: realtime:listen could not be started (".class_basename($e).').');
            }
        }

        return $running;
    }
}
