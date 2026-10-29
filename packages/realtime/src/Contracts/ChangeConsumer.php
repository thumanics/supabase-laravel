<?php

declare(strict_types=1);

namespace SupabaseLaravel\Realtime\Contracts;

use SupabaseLaravel\Realtime\Outbox\OutboxEntry;
use SupabaseLaravel\Realtime\Publications\Publication;

/**
 * Extension point of the outbox consumer: another package (webhooks, search
 * indexing, audit...) receives every change of a published table that the
 * drain hands to the dispatcher, in the claiming transaction of the entry.
 *
 * `consume()` runs inside the savepoint of the entry: throwing records the
 * failure on the outbox row (attempts + last_error), which is then retried
 * by a later pass together with the broadcast. Keep it short and
 * transactional (write rows, queue jobs after commit); do the slow work in
 * a job.
 */
interface ChangeConsumer
{
    public function consume(OutboxEntry $entry, Publication $publication): void;

    /**
     * Start of a drain pass: forget what was cached by the previous one.
     */
    public function flush(): void;
}
