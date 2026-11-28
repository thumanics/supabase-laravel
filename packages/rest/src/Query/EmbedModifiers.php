<?php

namespace SupabaseLaravel\Rest\Query;

/**
 * What the query string asks of one embedded resource:
 * `posts.title=eq.x`, `posts.or=(...)`, `posts.order=id.desc`, `posts.limit=3`.
 */
final class EmbedModifiers
{
    /**
     * @param  list<Condition|LogicGroup>  $filters
     * @param  list<OrderTerm>  $order
     */
    public function __construct(
        public readonly array $filters = [],
        public readonly array $order = [],
        public readonly ?int $limit = null,
    ) {}
}
