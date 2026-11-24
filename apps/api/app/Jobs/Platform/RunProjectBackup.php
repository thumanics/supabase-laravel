<?php

declare(strict_types=1);

namespace App\Jobs\Platform;

use App\Models\Platform\PlatformProject;
use App\Platform\Backup\ProjectBackups;
use App\Platform\Provisioning\ProvisioningException;
use App\Projects\Queue\PlatformJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Backup of one project asked from the console. A job of the platform: it
 * carries no project and runs in the context of the installation. Never
 * retried: the outcome is the `backup` operation of the project.
 */
class RunProjectBackup implements PlatformJob, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    /**
     * Longer than the dump may take (`projects.backup.timeout`): pg_dump is
     * stopped by its own limit, and the run ends by itself (operation closed,
     * temporary dump deleted) before the worker would kill it. `retry_after`
     * of the queue connection must be longer still.
     */
    public int $timeout;

    public function __construct(public readonly int $projectId, public readonly ?string $requestedBy = null)
    {
        $this->timeout = max(1, (int) config('projects.backup.timeout', 3600)) + 600;
    }

    public function handle(ProjectBackups $backups): void
    {
        $project = PlatformProject::query()->find($this->projectId);

        if ($project === null) {
            return;
        }

        try {
            $backups->backup($project, $this->requestedBy);
        } catch (ProvisioningException) {
            // Another operation holds the project: asked again later.
        }
    }
}
