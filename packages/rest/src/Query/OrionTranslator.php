<?php

namespace SupabaseLaravel\Rest\Query;

use Illuminate\Database\Eloquent\Model;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Support\SchemaInspector;

/**
 * Translates a parsed PostgREST query into Orion search parameters
 * (`filters`, `sort`, `includes`), checking every column and relation
 * against the schema and the controller's Orion whitelists so that nothing
 * is silently ignored.
 */
class OrionTranslator
{
    /**
     * Operator used by Orion for each PostgREST operator, plain and negated.
     */
    private const OPERATORS = [
        'eq' => ['=', '!='],
        'neq' => ['!=', '='],
        'gt' => ['>', '<='],
        'gte' => ['>=', '<'],
        'lt' => ['<', '>='],
        'lte' => ['<=', '>'],
        'like' => ['like', 'not like'],
        'ilike' => ['ilike', 'not ilike'],
        'in' => ['in', 'not in'],
        'is' => ['=', '!='],
    ];

    public function __construct(private readonly SchemaInspector $schema) {}

    /**
     * @return list<array<string, mixed>> Orion filter descriptors
     */
    public function filters(RestQuery $query, OrionGateway $gateway): array
    {
        $root = $query->filters->normalized();

        return array_map(fn (Condition|LogicGroup $child): array => $this->filter($child, 'and', $gateway), $root->children);
    }

    /**
     * @return list<array{field: string, direction: string}>
     */
    public function sort(RestQuery $query, OrionGateway $gateway): array
    {
        $sort = [];
        foreach ($query->order as $term) {
            $this->assertColumn($gateway, $term->column, 'order by', $gateway->isSortable($term->column), 'sortableBy()');
            $sort[] = ['field' => $term->column, 'direction' => $term->direction];
        }

        return $sort;
    }

    /**
     * Embedded relations, checked against the model and the controller's
     * includes() whitelist.
     *
     * @return list<array{relation: string}>
     */
    public function includes(RestQuery $query, OrionGateway $gateway): array
    {
        $includes = [];
        foreach ($query->embeddedPaths() as $path) {
            $this->assertRelation($gateway, $path);
            $includes[] = ['relation' => $path];
        }

        return $includes;
    }

    /**
     * @param  list<string>  $columns
     */
    public function assertColumnsExist(OrionGateway $gateway, array $columns): void
    {
        foreach ($columns as $column) {
            if (! $this->schema->hasColumn($gateway->model(), $column)) {
                throw RestException::columnNotFound($gateway->table(), $column);
            }
        }
    }

    /**
     * @param  'and'|'or'  $type
     * @return array<string, mixed>
     */
    private function filter(Condition|LogicGroup $node, string $type, OrionGateway $gateway): array
    {
        if ($node instanceof LogicGroup) {
            return [
                'type' => $type,
                'nested' => array_map(fn (Condition|LogicGroup $child): array => $this->filter($child, $node->type, $gateway), $node->children),
            ];
        }

        $this->assertColumn($gateway, $node->column, 'filter on', $gateway->isFilterable($node->column), 'filterableBy()');

        $value = $node->value;
        if (in_array($node->operator, ['like', 'ilike'], true) && is_string($value)) {
            $value = str_replace('*', '%', $value);
        }

        return [
            'type' => $type,
            'field' => $node->column,
            'operator' => self::OPERATORS[$node->operator][$node->negated ? 1 : 0],
            'value' => $value,
        ];
    }

    private function assertColumn(OrionGateway $gateway, string $column, string $usage, bool $whitelisted, string $whitelist): void
    {
        $this->assertColumnsExist($gateway, [$column]);

        if (! $whitelisted) {
            throw RestException::columnNotAllowed(
                $gateway->table(),
                $column,
                $usage,
                "Add '{$column}' to {$whitelist} of ".get_class($gateway->controller()).'.',
            );
        }
    }

    private function assertRelation(OrionGateway $gateway, string $path): void
    {
        $model = $gateway->model();
        foreach (explode('.', $path) as $segment) {
            if (! $model instanceof Model || ! $model->isRelation($segment)) {
                throw RestException::relationshipNotFound($gateway->table(), $path);
            }
            $model = $model->{$segment}()->getRelated();
        }

        if (! $gateway->isIncludable($path)) {
            throw RestException::relationshipNotFound(
                $gateway->table(),
                $path,
                "Add '{$path}' to includes() of ".get_class($gateway->controller()).'.',
            );
        }
    }
}
