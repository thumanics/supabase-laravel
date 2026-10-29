<?php

declare(strict_types=1);

namespace SupabaseLaravel\Vector\Rest;

use SupabaseLaravel\Rest\Contracts\QueryEmbedder;
use SupabaseLaravel\Vector\Embeddings\EmbeddingManager;
use SupabaseLaravel\Vector\Indexing\EmbeddedTableRegistry;

/**
 * Embeds the `query_text` argument of POST /rest/v1/rpc/match_{table} with
 * the provider of that table (`vector.tables.{table}.provider`), or the
 * default one for a table that is not declared there.
 */
class QueryTextEmbedder implements QueryEmbedder
{
    public function __construct(
        private readonly EmbeddingManager $embeddings,
        private readonly EmbeddedTableRegistry $tables,
    ) {}

    public function embed(string $text, string $table, string $column): array
    {
        $declared = $this->tables->find($table);
        $provider = $declared !== null && $declared->column === $column ? $declared->provider : null;

        return $this->embeddings->driver($provider)->embed([$text])[0] ?? [];
    }
}
