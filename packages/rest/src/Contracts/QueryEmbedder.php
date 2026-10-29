<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Contracts;

/**
 * Turns the `query_text` argument of POST /rest/v1/rpc/match_{table} into
 * the vector compared with the table's embedding column. Bound by the
 * vector package (packages/vector); without a binding only
 * `query_embedding` is accepted.
 */
interface QueryEmbedder
{
    /**
     * @return list<float>
     */
    public function embed(string $text, string $table, string $column): array;
}
