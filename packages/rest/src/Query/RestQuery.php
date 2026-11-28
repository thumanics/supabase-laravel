<?php

namespace SupabaseLaravel\Rest\Query;

/**
 * A parsed PostgREST query string.
 */
final class RestQuery
{
    /**
     * @param  list<SelectField>  $select
     * @param  list<OrderTerm>  $order
     * @param  list<string>|null  $onConflict
     * @param  list<string>|null  $columns
     * @param  array<string, EmbedModifiers>  $embedded  by embed path as written (`posts`, `posts.comments`)
     */
    public function __construct(
        public readonly array $select,
        public readonly LogicGroup $filters,
        public readonly array $order = [],
        public readonly ?int $limit = null,
        public readonly ?int $offset = null,
        public readonly ?array $onConflict = null,
        public readonly ?array $columns = null,
        public readonly array $embedded = [],
    ) {}

    public function hasFilters(): bool
    {
        return ! $this->filters->isEmpty();
    }

    /**
     * Embedded relations as dotted paths (`roles`, `roles.permissions`).
     *
     * @return list<string>
     */
    public function embeddedPaths(): array
    {
        return self::pathsOf($this->select, '');
    }

    /**
     * @param  list<SelectField>  $fields
     * @return list<string>
     */
    private static function pathsOf(array $fields, string $prefix): array
    {
        $paths = [];
        foreach ($fields as $field) {
            if (! $field->isEmbed()) {
                continue;
            }
            $path = $prefix.$field->relation();
            $paths[] = $path;
            array_push($paths, ...self::pathsOf($field->children ?? [], $path.'.'));
        }

        return array_values(array_unique($paths));
    }
}
