<?php

namespace SupabaseLaravel\Rest\Query;

/**
 * One item of `select=`: a column (`name`, `alias:name`), the star, or an
 * embedded relation (`roles(name)`, `alias:roles(*)`, `roles!inner(*)`,
 * `users!author(*)`).
 */
final class SelectField
{
    /**
     * @param  list<SelectField>|null  $children  null for a column, the embedded selection otherwise
     * @param  bool  $inner  `!inner`: parent rows without a matching embedded row are left out
     * @param  string|null  $hint  `name!hint`: the Eloquent relation to follow, when it is not `name`
     */
    public function __construct(
        public readonly string $name,
        public readonly ?string $alias = null,
        public readonly ?array $children = null,
        public readonly bool $inner = false,
        public readonly ?string $hint = null,
    ) {}

    /**
     * The Eloquent relation behind an embed.
     */
    public function relation(): string
    {
        return $this->hint ?? $this->name;
    }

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
