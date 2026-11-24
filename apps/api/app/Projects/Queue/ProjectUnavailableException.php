<?php

declare(strict_types=1);

namespace App\Projects\Queue;

use RuntimeException;

/**
 * A queued job cannot run: its project is suspended, being created, gone, or
 * the job carries no project while one is required. The message never holds
 * anything but the reference and the reason.
 */
final class ProjectUnavailableException extends RuntimeException
{
    public function __construct(public readonly string $reason, public readonly ?string $ref = null)
    {
        parent::__construct('Queued job not run: '.$reason.($ref === null ? '' : ' (project '.$ref.')').'.');
    }
}
