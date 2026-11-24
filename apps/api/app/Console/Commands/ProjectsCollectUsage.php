<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Platform\PlatformProject;
use App\Platform\Provisioning\ProjectCommand;
use App\Platform\Usage\ProjectUsageCollector;
use App\Projects\Project;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Measures what one project, or every active one (`--all`), used today (or
 * on `--day`) and writes it to `project_usage_daily`, with the limits of the
 * platform the project goes over. Rerunnable: the row of the day is replaced.
 */
class ProjectsCollectUsage extends ProjectCommand
{
    protected $signature = 'projects:collect-usage {ref? : Reference of the project} {--all : Every active project} {--day= : Day to measure (YYYY-MM-DD, default: today)}';

    protected $description = 'Collect the daily usage of the projects (database, storage, requests, realtime, users)';

    public function handle(ProjectUsageCollector $collector): int
    {
        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        $ref = $this->argument('ref');

        if ((bool) $this->option('all') === is_string($ref)) {
            $this->error('Give the reference of a project, or --all.');

            return self::FAILURE;
        }

        $day = null;

        if (is_string($this->option('day')) && $this->option('day') !== '') {
            try {
                $day = Carbon::createFromFormat('!Y-m-d', (string) $this->option('day'));
            } catch (Throwable) {
                $day = null;
            }

            if (! $day instanceof Carbon) {
                $this->error('The day is not a date (YYYY-MM-DD).');

                return self::FAILURE;
            }
        }

        if (is_string($ref)) {
            $project = $this->findProject($ref);

            if ($project === null) {
                return self::FAILURE;
            }

            $projects = [$project];
        } else {
            $projects = PlatformProject::query()->where('status', Project::STATUS_ACTIVE)->orderBy('id')->get()->all();
        }

        $exit = self::SUCCESS;

        foreach ($projects as $project) {
            if ($project->status !== Project::STATUS_ACTIVE) {
                $this->error("Project {$project->ref}: not active, nothing measured.");
                $exit = self::FAILURE;

                continue;
            }

            try {
                $row = $collector->collect($project, $day);
            } catch (Throwable $e) {
                $this->error("Project {$project->ref}: usage not collected (".class_basename($e).').');
                report($e);
                $exit = self::FAILURE;

                continue;
            }

            $over = (array) $row->over_limits;
            $this->line("Project {$project->ref}: usage collected".($over === [] ? '.' : ', over limits: '.implode(', ', $over).'.'));
        }

        return $exit;
    }
}
