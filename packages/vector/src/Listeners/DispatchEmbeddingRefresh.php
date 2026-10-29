<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Listeners;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Model;
use SupabaseLaravel\Vector\Indexing\EmbeddedTableRegistry;
use SupabaseLaravel\Vector\Jobs\RefreshEmbedding;

/**
 * Wildcard listener of `eloquent.created: *` and `eloquent.updated: *`:
 * when a model of an embedded table is created, or updated on one of its
 * source columns, queue the recomputation of its embedding once the
 * transaction commits. Writes through /rest/v1 are Eloquent writes
 * (Orion), so they are covered without observing each model class; the
 * embedding update itself is a plain query and fires no model event.
 */
class DispatchEmbeddingRefresh
{
    public const CREATED = 'eloquent.created:';

    public const UPDATED = 'eloquent.updated:';

    public function __construct(
        private readonly EmbeddedTableRegistry $tables,
        private readonly Dispatcher $bus,
        private readonly Repository $config,
    ) {}

    /**
     * @param  array<int, mixed>  $payload
     */
    public function handle(string $event, array $payload): void
    {
        $model = $payload[0] ?? null;

        if (! $model instanceof Model || ! (bool) $this->config->get('vector.enabled', true)) {
            return;
        }

        $table = $this->tables->find($model->getTable());
        if ($table === null) {
            return;
        }

        if (! str_starts_with($event, self::CREATED) && ! $model->wasChanged($table->sources)) {
            return;
        }

        $key = $model->getAttribute($table->key);
        if (! is_int($key) && ! is_string($key)) {
            return;
        }

        $this->bus->dispatch((new RefreshEmbedding($table->table, $key))->afterCommit());
    }
}
