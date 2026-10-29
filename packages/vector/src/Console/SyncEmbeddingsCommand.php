<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Console;

use Illuminate\Console\Command;
use SupabaseLaravel\Rls\RlsManager;
use SupabaseLaravel\Vector\Indexing\EmbeddedTable;
use SupabaseLaravel\Vector\Indexing\EmbeddedTableRegistry;
use SupabaseLaravel\Vector\Indexing\RefreshOutcome;
use SupabaseLaravel\Vector\Indexing\RefreshRowEmbedding;
use SupabaseLaravel\Vector\Jobs\RefreshEmbedding;

/**
 * Catches up the embeddings of the configured tables: rows written with
 * plain SQL, seeded, or whose provider failed. Each row is hashed and only
 * the stale ones (or all of them with --force) are embedded, in the
 * foreground or as queued jobs (--queue).
 */
class SyncEmbeddingsCommand extends Command
{
    protected $signature = 'vector:sync
        {table? : One of config(\'vector.tables\'); all of them when omitted}
        {--force : Recompute even when the source text did not change}
        {--queue : Dispatch one RefreshEmbedding job per row instead of embedding here}
        {--chunk=500 : Rows read per batch}';

    protected $description = 'Recompute the missing or stale embeddings of the configured tables';

    public function handle(EmbeddedTableRegistry $registry, RefreshRowEmbedding $refresh, RlsManager $rls): int
    {
        if (! (bool) config('vector.enabled', true)) {
            $this->components->warn('vector.enabled is false: nothing to do.');

            return self::SUCCESS;
        }

        $name = $this->argument('table');
        $tables = $registry->all();

        if (is_string($name) && $name !== '') {
            if (! isset($tables[$name])) {
                $this->components->error("[{$name}] is not declared in vector.tables.");

                return self::FAILURE;
            }
            $tables = [$name => $tables[$name]];
        }

        foreach ($tables as $table) {
            $this->sync($table, $refresh, $rls);
        }

        return self::SUCCESS;
    }

    private function sync(EmbeddedTable $table, RefreshRowEmbedding $refresh, RlsManager $rls): void
    {
        $force = (bool) $this->option('force');
        $queue = (bool) $this->option('queue');
        $chunk = max(1, (int) $this->option('chunk'));
        $counts = ['queued' => 0];
        foreach (RefreshOutcome::cases() as $case) {
            $counts[$case->value] = 0;
        }

        $keys = $rls->asService(fn (): array => $rls->connection()->table($table->table)->orderBy($table->key)->pluck($table->key)->all());

        foreach (array_chunk($keys, $chunk) as $batch) {
            foreach ($batch as $key) {
                if (! is_int($key) && ! is_string($key)) {
                    continue;
                }
                if ($queue) {
                    RefreshEmbedding::dispatch($table->table, $key, $force);
                    $counts['queued']++;

                    continue;
                }
                $counts[$refresh->refresh($table, $key, $force)->value]++;
            }
        }

        $summary = implode(', ', array_map(fn (string $name, int $count): string => "{$count} {$name}", array_keys($counts), $counts));
        $this->components->info("{$table->table}.{$table->column}: {$summary}");
    }
}
