<?php

namespace SupabaseLaravel\Rest\Query;

/**
 * One term of `order=col.desc.nullslast`.
 */
final class OrderTerm
{
    /**
     * @param  'asc'|'desc'  $direction
     * @param  'first'|'last'|null  $nulls
     */
    public function __construct(
        public readonly string $column,
        public readonly string $direction = 'asc',
        public readonly ?string $nulls = null,
    ) {}
}
