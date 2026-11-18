<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Push;

use RuntimeException;

/**
 * Another request recorded this mutation id while this one was applying it:
 * thrown inside the mutation's savepoint so that what it wrote is undone, the
 * answer is then the other request's outcome (a `duplicate`).
 */
class MutationRaced extends RuntimeException
{
    public function report(): void {}
}
