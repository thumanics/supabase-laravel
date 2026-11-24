<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Platform\Backup\ProjectBackups;
use App\Platform\Provisioning\ProjectCommand;
use App\Platform\Provisioning\ProvisioningException;

/**
 * Restores ONE project from one of its archives, without touching any other
 * project.
 *
 * Default: the dump is restored into a new database owned by the role of the
 * project, then the names are swapped (the project answers 503 during the
 * swap). The database that was live is kept under the name printed, or
 * dropped with `--drop-previous`.
 *
 * `--in-place`: restored over the live database (what the dump recreates is
 * dropped first), after a confirmation (`--force` to skip it).
 */
class ProjectsRestore extends ProjectCommand
{
    protected $signature = 'projects:restore {ref : Reference of the project} {archive : File name of the archive, or "latest"}
        {--in-place : Restore over the live database instead of swapping a new one in}
        {--with-files : Also put the files of the archive back under the storage root}
        {--drop-previous : After the swap, drop the database that was live}
        {--force : Do not ask for a confirmation}
        {--list : List the archives of the project and exit}';

    protected $description = 'Restore a project from one of its backup archives (targeted: no other project is touched)';

    public function handle(ProjectBackups $backups): int
    {
        if (! $this->registryReady()) {
            return self::FAILURE;
        }

        $project = $this->findProject((string) $this->argument('ref'));

        if ($project === null) {
            return self::FAILURE;
        }

        if ((bool) $this->option('list')) {
            foreach ($backups->archives($project) as $archive) {
                $this->line($archive['name'].'  '.$archive['size'].' bytes  '.$archive['created_at']);
            }

            return self::SUCCESS;
        }

        $inPlace = (bool) $this->option('in-place');
        $question = $inPlace
            ? "Restore project {$project->ref} IN PLACE? Its current data is replaced by the archive."
            : "Restore project {$project->ref} and swap the restored database in?";

        if (! (bool) $this->option('force') && ! $this->confirm($question)) {
            $this->error('Restore cancelled.');

            return self::FAILURE;
        }

        try {
            $operation = $backups->restore(
                $project,
                (string) $this->argument('archive'),
                $inPlace,
                (bool) $this->option('with-files'),
                (bool) $this->option('drop-previous'),
                'cli',
            );
        } catch (ProvisioningException $e) {
            $this->error("Project {$project->ref}: {$e->getMessage()}");

            return self::FAILURE;
        }

        if ($operation->status === 'done' && str_starts_with((string) $operation->step, 'swap:')) {
            $this->line('The previous database is kept as '.substr((string) $operation->step, 5).' (drop it once the restore is checked).');
        }

        return $this->report($operation, $project->ref);
    }
}
