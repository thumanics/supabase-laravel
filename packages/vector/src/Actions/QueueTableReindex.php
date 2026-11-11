<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Actions;

use SupabaseLaravel\Rls\RlsManager;
use SupabaseLaravel\Vector\Indexing\EmbeddedTable;
use SupabaseLaravel\Vector\Jobs\RefreshEmbedding;

/**
 * Queue the existing RefreshEmbedding job for every row of a configured
 * table, what `php artisan vector:sync {table} --queue` does. Without
 * `force` a job whose source text did not change leaves the row as it is.
 */
final class QueueTableReindex
{
    public function __construct(private readonly RlsManager $rls) {}

    /**
     * @return int number of jobs queued
     */
    public function handle(EmbeddedTable $table, bool $force = false): int
    {
        $keys = $this->rls->asService(
            fn (): array => $this->rls->connection()->table($table->table)->orderBy($table->key)->pluck($table->key)->all()
        );
        $queued = 0;

        foreach ($keys as $key) {
            if (! is_int($key) && ! is_string($key)) {
                continue;
            }

            RefreshEmbedding::dispatch($table->table, $key, $force);
            $queued++;
        }

        return $queued;
    }
}
