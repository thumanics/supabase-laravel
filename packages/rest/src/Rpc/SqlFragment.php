<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Rpc;

use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Grammar;

/**
 * A piece of SQL assembled from grammar-wrapped identifiers and the
 * pgvector operators of a match_{table} call, e.g.
 * `"documents"."embedding" <=> cast(? as vector)`. The query vector is
 * always a binding, never interpolated.
 */
final class SqlFragment implements Expression
{
    public function __construct(private readonly string $sql) {}

    public function getValue(Grammar $grammar): string
    {
        return $this->sql;
    }
}
