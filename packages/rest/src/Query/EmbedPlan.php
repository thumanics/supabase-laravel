<?php

namespace SupabaseLaravel\Rest\Query;

/**
 * One embedded relation of `select=`, checked against the model and the
 * controller's whitelists: whether it is an inner join (`rel!inner(...)`,
 * the parent rows without a matching child are left out), and the
 * filters, order and limit of its rows.
 */
final class EmbedPlan
{
    /**
     * @param  string  $relation  Eloquent relation name on the parent model
     * @param  list<Condition|LogicGroup>  $filters  normalized (negations on the leaves)
     * @param  list<OrderTerm>  $order
     * @param  list<EmbedPlan>  $children
     */
    public function __construct(
        public readonly string $relation,
        public readonly bool $inner = false,
        public readonly array $filters = [],
        public readonly array $order = [],
        public readonly ?int $limit = null,
        public readonly array $children = [],
    ) {}

    /**
     * False when the plain eager load Orion already set up is enough.
     */
    public function constrains(): bool
    {
        if ($this->inner || $this->filters !== [] || $this->order !== [] || $this->limit !== null) {
            return true;
        }

        foreach ($this->children as $child) {
            if ($child->constrains()) {
                return true;
            }
        }

        return false;
    }
}
