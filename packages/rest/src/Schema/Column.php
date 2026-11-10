<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Schema;

/**
 * One column of a table, as PostgreSQL's information_schema describes it.
 */
final class Column
{
    /**
     * @param  string  $dataType  information_schema.columns.data_type (`integer`, `character varying`, `ARRAY`, `USER-DEFINED`...)
     * @param  string  $udtName  underlying type (`int4`, `varchar`, `_text` for text[], the enum's name...)
     * @param  list<string>  $enumValues  labels of an enum column (or of the elements of an enum array)
     * @param  string|null  $default  information_schema.columns.column_default (`now()`, `'draft'::text`...), null without one
     */
    public function __construct(
        public readonly string $name,
        public readonly int $position,
        public readonly string $dataType,
        public readonly string $udtName,
        public readonly bool $nullable,
        public readonly bool $hasDefault,
        public readonly bool $generated,
        public readonly ?int $maxLength,
        public readonly bool $primaryKey,
        public readonly array $enumValues = [],
        public readonly ?string $default = null,
    ) {}

    public function isArray(): bool
    {
        return $this->dataType === 'ARRAY';
    }

    public function isEnum(): bool
    {
        return $this->enumValues !== [];
    }

    /**
     * Type name without the array marker (`_int4` → `int4`).
     */
    public function baseType(): string
    {
        return $this->isArray() ? ltrim($this->udtName, '_') : $this->udtName;
    }

    /**
     * May be left out of an insert: nullable, defaulted, identity or generated.
     */
    public function isOptionalOnInsert(): bool
    {
        return $this->nullable || $this->hasDefault || $this->generated;
    }
}
