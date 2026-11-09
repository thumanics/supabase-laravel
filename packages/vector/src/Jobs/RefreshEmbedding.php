<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use SupabaseLaravel\Vector\Exceptions\EmbeddingException;
use SupabaseLaravel\Vector\Indexing\EmbeddedTableRegistry;
use SupabaseLaravel\Vector\Indexing\RefreshOutcome;
use SupabaseLaravel\Vector\Indexing\RefreshRowEmbedding;

/**
 * Recomputes the embedding of one row of an embedded table, on the queue
 * of `config('vector.queue')`. Dispatched after the commit of the write
 * that changed a source column, or by `php artisan vector:sync`.
 *
 * A provider failure (network, HTTP status) is retried with backoff; a
 * vector of the wrong dimension is a configuration error (column vs.
 * model) that no retry fixes, so the job fails at once.
 */
class RefreshEmbedding implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    public function __construct(
        public readonly string $table,
        public readonly int|string $key,
        public readonly bool $force = false,
    ) {
        $this->onQueue((string) config('vector.queue.queue', 'embeddings'));

        $connection = config('vector.queue.connection');
        if (is_string($connection) && $connection !== '') {
            $this->onConnection($connection);
        }
    }

    public function handle(EmbeddedTableRegistry $tables, RefreshRowEmbedding $refresh): RefreshOutcome
    {
        if (! (bool) config('vector.enabled', true)) {
            return RefreshOutcome::Unchanged;
        }

        $table = $tables->find($this->table);
        if ($table === null) {
            return RefreshOutcome::Missing;
        }

        try {
            return $refresh->refresh($table, $this->key, $this->force);
        } catch (EmbeddingException $exception) {
            if ($exception->isDimensionMismatch()) {
                $this->fail($exception);
            }

            throw $exception;
        }
    }
}
