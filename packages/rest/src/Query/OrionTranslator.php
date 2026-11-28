<?php

namespace SupabaseLaravel\Rest\Query;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrManyThrough;
use Illuminate\Database\Eloquent\Relations\Relation;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Support\RelationResolver;
use SupabaseLaravel\Rest\Support\SchemaInspector;

/**
 * Translates a parsed PostgREST query into Orion search parameters
 * (`filters`, `sort`, `includes`), checking every column and relation
 * against the schema and the controller's Orion whitelists so that nothing
 * is silently ignored.
 *
 * What Orion cannot express is checked the same way and handed back for
 * FilterCompiler: the filters that use an operator Orion does not know
 * ({@see compiledFilters()}) and what the query asks of the embedded
 * resources ({@see embedPlans()}).
 */
class OrionTranslator
{
    /**
     * Operator used by Orion for each PostgREST operator, plain and negated.
     */
    private const OPERATORS = FilterCompiler::COMPARISONS + [
        'in' => ['in', 'not in'],
        'is' => ['=', '!='],
    ];

    public function __construct(
        private readonly SchemaInspector $schema,
        private readonly FilterCompiler $compiler,
    ) {}

    /**
     * The filters Orion applies. A top-level filter that uses, at any
     * depth, an operator Orion does not know is left to compiledFilters().
     *
     * @return list<array<string, mixed>> Orion filter descriptors
     */
    public function filters(RestQuery $query, OrionGateway $gateway): array
    {
        $filters = [];
        foreach ($query->filters->normalized()->children as $child) {
            if (! $this->isCompiled($child)) {
                $filters[] = $this->filter($child, 'and', $gateway);
            }
        }

        return $filters;
    }

    /**
     * The top-level filters Orion cannot apply, normalized, every column
     * checked like Orion's: it exists and is in filterableBy().
     *
     * @return list<Condition|LogicGroup>
     */
    public function compiledFilters(RestQuery $query, OrionGateway $gateway): array
    {
        $nodes = array_values(array_filter(
            $query->filters->normalized()->children,
            fn (Condition|LogicGroup $child): bool => $this->isCompiled($child),
        ));

        $this->compiler->assertDepth($nodes);
        foreach ($this->conditionsOf($nodes) as $condition) {
            $this->assertColumn($gateway, $condition->column, 'filter on', $gateway->isFilterable($condition->column), 'filterableBy()');
        }

        return $nodes;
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
        $this->assertHints($gateway, $query->select, $gateway->model());

        return $includes;
    }

    /**
     * What the query asks of each embedded relation beyond loading it:
     * `!inner`, and the `rel.column=`, `rel.or=`, `rel.order=` and
     * `rel.limit=` parameters. A column of an embedded resource must exist
     * on the related table and be whitelisted on the requested table as
     * `relation.column` (Orion's own convention for filterableBy() and
     * sortableBy()); the key of the related table is always accepted.
     *
     * Call after includes(): the relations are known to exist.
     *
     * @return list<EmbedPlan>
     */
    public function embedPlans(RestQuery $query, OrionGateway $gateway): array
    {
        $used = [];
        $plans = $this->plansOf($gateway, $query, $query->select, $gateway->model(), [''], '', $used);

        foreach (array_keys($query->embedded) as $path) {
            if (! isset($used[$path])) {
                throw RestException::embedNotSelected($path);
            }
        }

        return $plans;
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

    private function isCompiled(Condition|LogicGroup $node): bool
    {
        return $node instanceof Condition ? $node->isExtended() : $node->hasExtended();
    }

    /**
     * @param  list<Condition|LogicGroup>  $nodes
     * @return list<Condition>
     */
    private function conditionsOf(array $nodes): array
    {
        $conditions = [];
        foreach ($nodes as $node) {
            if ($node instanceof Condition) {
                $conditions[] = $node;
            } else {
                array_push($conditions, ...$this->conditionsOf($node->children));
            }
        }

        return $conditions;
    }

    /**
     * @param  list<SelectField>  $fields
     * @param  list<string>  $writtenPrefixes  how the query string may name the parent embed (alias or name at each level), each ending with a dot unless at the root
     * @param  array<string, true>  $used  keys of `$query->embedded` that matched an embed of `select=`
     * @return list<EmbedPlan>
     */
    private function plansOf(OrionGateway $gateway, RestQuery $query, array $fields, Model $model, array $writtenPrefixes, string $relationPrefix, array &$used): array
    {
        $plans = [];
        foreach ($fields as $field) {
            if (! $field->isEmbed()) {
                continue;
            }

            $relation = RelationResolver::resolve($model, $field->relation());
            if ($relation === null) {
                throw RestException::relationshipNotFound($gateway->table(), $relationPrefix.$field->relation());
            }
            $related = $relation->getRelated();
            $path = $relationPrefix.$field->relation();

            $written = [];
            $filters = [];
            $order = [];
            $limit = null;
            foreach ($writtenPrefixes as $prefix) {
                foreach (array_unique([$field->outputKey(), $field->name]) as $name) {
                    $written[] = $prefix.$name.'.';
                    $modifiers = $query->embedded[$prefix.$name] ?? null;
                    if ($modifiers === null) {
                        continue;
                    }
                    $used[$prefix.$name] = true;
                    array_push($filters, ...$modifiers->filters);
                    array_push($order, ...$modifiers->order);
                    $limit = $modifiers->limit ?? $limit;
                }
            }

            $filters = (new LogicGroup('and', $filters))->normalized()->children;
            $this->compiler->assertDepth($filters);
            foreach ($this->conditionsOf($filters) as $condition) {
                $this->assertEmbeddedColumn($gateway, $related, $path, $condition->column, 'filter on', 'filterableBy()');
            }
            foreach ($order as $term) {
                $this->assertEmbeddedColumn($gateway, $related, $path, $term->column, 'order by', 'sortableBy()');
            }
            if ($limit !== null && ! ($relation instanceof HasOneOrMany || $relation instanceof BelongsToMany || $relation instanceof HasOneOrManyThrough)) {
                throw RestException::unsupported("Limiting the embedded resource '{$path}' (\"limit\")", 'Only a to-many relation can be limited per parent row.');
            }

            $plans[] = new EmbedPlan(
                $field->relation(),
                $field->inner,
                $filters,
                $order,
                $limit,
                $this->plansOf($gateway, $query, $field->children ?? [], $related, $written, $path.'.', $used),
            );
        }

        return $plans;
    }

    private function assertEmbeddedColumn(OrionGateway $gateway, Model $related, string $path, string $column, string $usage, string $whitelist): void
    {
        if (! $this->schema->hasColumn($related, $column)) {
            throw RestException::columnNotFound($related->getTable(), $column);
        }

        $whitelisted = $column === $related->getKeyName() || ($whitelist === 'filterableBy()'
            ? $gateway->isFilterable("{$path}.{$column}")
            : $gateway->isSortable("{$path}.{$column}"));

        if (! $whitelisted) {
            throw RestException::columnNotAllowed(
                $related->getTable(),
                $column,
                $usage,
                "Add '{$path}.{$column}' to {$whitelist} of ".get_class($gateway->controller()).'.',
            );
        }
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

    /**
     * The whitelist first: a name the controller does not list in includes()
     * is refused before the model is asked anything. Then every segment must
     * be a relation the model DECLARES (RelationResolver): the name comes
     * from the query string, and `save`, `touch` or `delete` are methods of
     * every model too.
     */
    private function assertRelation(OrionGateway $gateway, string $path): void
    {
        $includable = $gateway->isIncludable($path);

        $model = $includable ? $gateway->model() : null;
        foreach ($includable ? explode('.', $path) : [] as $segment) {
            $relation = $model === null ? null : RelationResolver::resolve($model, $segment);
            if ($relation === null) {
                throw RestException::relationshipNotFound($gateway->table(), $path);
            }
            $model = $relation->getRelated();
        }

        if (! $includable) {
            $declared = $this->declares($gateway->model(), $path);

            throw RestException::relationshipNotFound(
                $gateway->table(),
                $path,
                $declared ? "Add '{$path}' to includes() of ".get_class($gateway->controller()).'.' : null,
            );
        }
    }

    /**
     * Whether the path is made of declared relations, to word the refusal
     * of a path that is not whitelisted. Reflection only: relation methods
     * are the only ones called.
     */
    private function declares(Model $model, string $path): bool
    {
        foreach (explode('.', $path) as $segment) {
            $relation = RelationResolver::resolve($model, $segment);
            if ($relation === null) {
                return false;
            }
            $model = $relation->getRelated();
        }

        return true;
    }

    /**
     * `users!author(*)`: the hint is the Eloquent relation to follow, and
     * it must lead to the table the embed names (or carry that name itself).
     *
     * @param  list<SelectField>  $fields
     */
    private function assertHints(OrionGateway $gateway, array $fields, Model $model): void
    {
        foreach ($fields as $field) {
            if (! $field->isEmbed()) {
                continue;
            }

            $relation = RelationResolver::resolve($model, $field->relation());
            if ($relation === null) {
                throw RestException::relationshipNotFound($gateway->table(), $field->relation());
            }
            $related = $relation->getRelated();
            if ($field->hint !== null && $field->name !== $field->hint && $related->getTable() !== $field->name) {
                throw RestException::relationshipNotFound(
                    $gateway->table(),
                    $field->name,
                    "The relation '{$field->hint}' leads to '{$related->getTable()}', not to '{$field->name}'. A hint is the name of an Eloquent relation.",
                );
            }

            $this->assertHints($gateway, $field->children ?? [], $related);
        }
    }
}
