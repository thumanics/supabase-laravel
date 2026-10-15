<?php

namespace SupabaseLaravel\Rest\Query;

/**
 * One horizontal filter: `column=[not.]operator.value`.
 */
final class Condition
{
    public const OPERATORS = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'like', 'ilike', 'in', 'is'];

    /**
     * @param  string|bool|list<string|null>|null  $value
     */
    public function __construct(
        public readonly string $column,
        public readonly string $operator,
        public readonly string|bool|array|null $value,
        public readonly bool $negated = false,
    ) {}

    public function negate(): self
    {
        return new self($this->column, $this->operator, $this->value, ! $this->negated);
    }
}
