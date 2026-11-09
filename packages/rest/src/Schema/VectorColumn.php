<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Schema;

/**
 * A pgvector column of an exposed table: `embedding vector(1536)`.
 */
final class VectorColumn
{
    /**
     * @param  int|null  $dimensions  null for an untyped `vector` column
     */
    public function __construct(
        public readonly string $name,
        public readonly ?int $dimensions,
    ) {}
}
