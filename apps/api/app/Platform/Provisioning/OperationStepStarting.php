<?php

declare(strict_types=1);

namespace App\Platform\Provisioning;

use App\Models\Platform\ProjectOperation;

/**
 * Dispatched before each step of an operation on a project (provision,
 * migrate, purge). A listener that throws stops the operation at that step.
 */
final class OperationStepStarting
{
    public function __construct(
        public readonly ProjectOperation $operation,
        public readonly string $step,
    ) {}
}
