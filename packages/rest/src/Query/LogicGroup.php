<?php

namespace SupabaseLaravel\Rest\Query;

/**
 * A logical combination of filters: the implicit top-level AND, `or=(...)`,
 * `and=(...)` and their `not.` forms.
 */
final class LogicGroup
{
    /**
     * @param  'and'|'or'  $type
     * @param  list<Condition|LogicGroup>  $children
     */
    public function __construct(
        public readonly string $type,
        public readonly array $children,
        public readonly bool $negated = false,
    ) {}

    /**
     * Pushes a negation down to the leaves (De Morgan), so that only
     * individually negated conditions remain.
     */
    public function normalized(): self
    {
        $type = $this->negated ? ($this->type === 'and' ? 'or' : 'and') : $this->type;

        $children = array_map(function (Condition|LogicGroup $child): Condition|LogicGroup {
            if ($child instanceof Condition) {
                return $this->negated ? $child->negate() : $child;
            }

            $child = $this->negated
                ? new self($child->type, $child->children, ! $child->negated)
                : $child;

            return $child->normalized();
        }, $this->children);

        return new self($type, $children);
    }

    public function isEmpty(): bool
    {
        return $this->children === [];
    }

    /**
     * True when a condition of this group, at any depth, uses an operator
     * Orion does not know.
     */
    public function hasExtended(): bool
    {
        foreach ($this->children as $child) {
            if ($child instanceof Condition ? $child->isExtended() : $child->hasExtended()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Groups nested in this one, itself included (Orion's "nested depth").
     */
    public function depth(): int
    {
        $depth = 0;
        foreach ($this->children as $child) {
            if ($child instanceof self) {
                $depth = max($depth, $child->depth());
            }
        }

        return $depth + 1;
    }
}
