<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Indexing;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use SupabaseLaravel\Rls\RlsManager;
use SupabaseLaravel\Vector\Embeddings\EmbeddingManager;
use SupabaseLaravel\Vector\Embeddings\VectorLiteral;
use SupabaseLaravel\Vector\Exceptions\EmbeddingException;

/**
 * Recomputes the embedding of one row, under the service role (the job
 * runs outside any request; RLS must not hide the row):
 *
 *  1. read the key, the source columns and the stored hash;
 *  2. hash the source text; same hash as stored -> nothing to do;
 *  3. empty text -> embedding NULL; otherwise ask the provider, check the
 *     dimensions against the table's, write the vector and the hash.
 *
 * The write is a plain query (no Eloquent event), so it never re-triggers
 * the listener that dispatched the job.
 */
class RefreshRowEmbedding
{
    public function __construct(
        private readonly RlsManager $rls,
        private readonly EmbeddingManager $embeddings,
    ) {}

    public function refresh(EmbeddedTable $table, int|string $key, bool $force = false): RefreshOutcome
    {
        return $this->rls->asService(function () use ($table, $key, $force): RefreshOutcome {
            $connection = $this->rls->connection();
            $row = $this->query($connection, $table)->where($table->key, $key)->first($table->readColumns());

            if ($row === null) {
                return RefreshOutcome::Missing;
            }

            $row = (array) $row;
            $text = $table->text($row);
            $hash = $table->hash($text);

            if (! $force && ($row[$table->hashColumn] ?? null) === $hash) {
                return RefreshOutcome::Unchanged;
            }

            if ($text === '') {
                $this->write($connection, $table, $key, null, $hash);

                return RefreshOutcome::Cleared;
            }

            $this->write($connection, $table, $key, $this->embed($table, $text), $hash);

            return RefreshOutcome::Updated;
        });
    }

    /**
     * @return list<float>
     */
    private function embed(EmbeddedTable $table, string $text): array
    {
        $vector = $this->embeddings->driver($table->provider)->embed([$text])[0] ?? [];

        if ($table->dimensions !== null && count($vector) !== $table->dimensions) {
            throw EmbeddingException::dimensions($table->table, $table->column, $table->dimensions, count($vector));
        }

        return $vector;
    }

    /**
     * @param  list<float>|null  $vector
     */
    private function write(ConnectionInterface $connection, EmbeddedTable $table, int|string $key, ?array $vector, string $hash): void
    {
        $this->query($connection, $table)->where($table->key, $key)->update([
            $table->column => $vector === null ? null : VectorLiteral::encode($vector),
            $table->hashColumn => $hash,
        ]);
    }

    private function query(ConnectionInterface $connection, EmbeddedTable $table): Builder
    {
        return $connection->table($table->table);
    }
}
