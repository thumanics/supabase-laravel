<?php

namespace SupabaseLaravel\Rest\Query;

/**
 * One item of `select=`: a column (`name`, `alias:name`), the star, or an
 * embedded relation (`roles(name)`, `alias:roles(*)`).
 */
final class SelectField
{
    /**
     * @param  list<SelectField>|null  $children  null for a column, the embedded selection otherwise
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $alias = null,
        public readonly ?array $children = null,
    ) {}

    public function isStar(): bool
    {
        return $this->name === '*';
    }

    public function isEmbed(): bool
    {
        return $this->children !== null;
    }

    public function outputKey(): string
    {
        return $this->alias ?? $this->name;
    }
}
