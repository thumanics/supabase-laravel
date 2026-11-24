<?php

declare(strict_types=1);

namespace App\Jobs\Platform;

use App\Models\Platform\ProjectOperation;
use App\Platform\Provisioning\ProjectProvisioner;
use App\Platform\Provisioning\ProvisioningException;
use App\Projects\Queue\PlatformJob;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Runs an operation of the management API (provision, migrate) on a worker.
 * A job of the platform: it carries no project and runs in the context of
 * the installation. Never retried by the queue: a failed operation is kept
 * in the registry and resumed with `projects:retry`.
 */
class RunProjectOperation implements PlatformJob, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public readonly int $operationId) {}

    public function handle(ProjectProvisioner $provisioner): void
    {
        $operation = ProjectOperation::query()->find($this->operationId);

        if ($operation === null) {
            return;
        }

        try {
            $provisioner->run($operation);
        } catch (ProvisioningException) {
            // Taken by another runner, or already done.
        }
    }
}
