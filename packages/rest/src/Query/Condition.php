<?php

namespace SupabaseLaravel\Rest\Query;

/**
 * One horizontal filter: `column=[not.]operator.value`.
 */
final class Condition
{
    /** Operators Orion applies itself. */
    public const BASIC = ['eq', 'neq', 'gt', 'gte', 'lt', 'lte', 'like', 'ilike', 'in', 'is'];

    /** Full text search: `fts(config).query`. */
    public const TEXT_SEARCH = ['fts', 'plfts', 'phfts', 'wfts'];

    /**
     * Operators Orion does not know (arrays, jsonb, ranges, full text,
     * regular expressions): compiled by FilterCompiler.
     */
    public const EXTENDED = ['cs', 'cd', 'ov', 'sl', 'sr', 'nxl', 'nxr', 'adj', 'fts', 'plfts', 'phfts', 'wfts', 'match', 'imatch', 'isdistinct'];

    public const OPERATORS = [...self::BASIC, ...self::EXTENDED];

    /**
     * @param  string|bool|list<string|null>|null  $value
     * @param  string|null  $config  text search configuration of `fts(english)`, an identifier
     */
    public function __construct(
        public readonly string $column,
        public readonly string $operator,
        public readonly string|bool|array|null $value,
        public readonly bool $negated = false,
        public readonly ?string $config = null,
    ) {}

    public function negate(): self
    {
        return new self($this->column, $this->operator, $this->value, ! $this->negated, $this->config);
    }

    public function isExtended(): bool
    {
        return in_array($this->operator, self::EXTENDED, true);
    }
}
