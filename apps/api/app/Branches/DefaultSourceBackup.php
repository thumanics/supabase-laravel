<?php

declare(strict_types=1);

namespace App\Branches;

use App\Models\Platform\PlatformProject;
use App\Platform\Backup\ProjectBackups;
use App\Projects\ProjectContext;
use Illuminate\Contracts\Console\Kernel;
use Throwable;

/**
 * Registry mode: the encrypted backup of the project (ProjectBackups, step
 * 11, database only). Single mode: the backup of the installation
 * (`backup:run --only-db`, to the backup disk, encrypted as configured).
 * No dump is ever left in clear on the disk.
 */
class DefaultSourceBackup implements SourceBackup
{
    public function __construct(
        private readonly ProjectContext $context,
        private readonly ProjectBackups $backups,
        private readonly Kernel $artisan,
    ) {}

    public function run(?string $requestedBy): string
    {
        try {
            if ($this->context->isRegistry()) {
                $project = PlatformProject::query()->where('ref', $this->context->current()->ref)->first();

                if ($project === null) {
                    throw new BranchException('backup_failed', 'The project is not in the registry: no backup was taken, nothing was merged.', 409);
                }

                $operation = $this->backups->backup($project, $requestedBy, false);

                if ($operation->status !== 'done') {
                    throw new BranchException('backup_failed', 'The backup taken before a merge failed, nothing was merged: '.$operation->error, 409);
                }

                return (string) $operation->step;
            }

            if ($this->artisan->call('backup:run', ['--only-db' => true, '--disable-notifications' => true]) !== 0) {
                throw new BranchException('backup_failed', 'The backup taken before a merge failed (backup:run), nothing was merged.', 409);
            }

            return 'backup:run --only-db';
        } catch (BranchException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new BranchException('backup_failed', 'The backup taken before a merge failed, nothing was merged: '.class_basename($e).'.', 409);
        }
    }
}
