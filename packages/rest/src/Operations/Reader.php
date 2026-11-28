<?php

namespace SupabaseLaravel\Rest\Operations;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Orion\Http\Requests\Request as OrionRequest;
use SupabaseLaravel\Rest\Exceptions\HookResponded;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Orion\OrionRequestFactory;
use SupabaseLaravel\Rest\Query\Condition;
use SupabaseLaravel\Rest\Query\EmbedPlan;
use SupabaseLaravel\Rest\Query\FilterCompiler;
use SupabaseLaravel\Rest\Query\OrionTranslator;
use SupabaseLaravel\Rest\Query\RestQuery;
use SupabaseLaravel\Rest\Rpc\SqlFragment;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads rows through the controller's Orion "search" pipeline: policy
 * check, the controller's own index query (scopes, beforeFilterApplied...),
 * Orion filters/sort/includes, index hooks and relation guarding. Only the
 * slicing (limit/offset/count) is done here, Orion paginating by page,
 * together with what Orion cannot express: the operators it does not know
 * and the constraints on embedded resources (FilterCompiler), added to the
 * controller's query, never in place of it.
 */
class Reader
{
    public function __construct(
        private readonly OrionRequestFactory $requests,
        private readonly OrionTranslator $translator,
        private readonly FilterCompiler $compiler,
    ) {}

    /**
     * @param  bool|'exact'|'planned'|'estimated'  $count  true: exact. `planned` is the planner's estimate of the filtered query, `estimated` an exact count up to `rest.max_rows` and the estimate beyond
     * @param  (Closure(Builder<Model>): void)|null  $tune  extra conditions, columns and ordering (applied before the `order=` terms and the key tie-breaker), e.g. a similarity search
     */
    public function select(Request $base, OrionGateway $gateway, RestQuery $query, Window $window, bool|string $count, ?Closure $tune = null): ReadResult
    {
        $request = $this->searchRequest($base, $gateway, $query, true);
        $compiled = $this->translator->compiledFilters($query, $gateway);
        $plans = $this->translator->embedPlans($query, $gateway);
        $perRowView = $this->authorizeListing($gateway, $query);

        $relations = $gateway->requestedRelations($request);
        $builder = $gateway->indexQuery($request, $relations);
        $this->compiler->apply($builder, $compiled);
        $this->constrain($builder, $plans);
        if ($tune !== null) {
            $tune($builder);
        }
        $this->finishOrdering($builder, $gateway, $query);

        $this->guardHook($gateway->beforeIndex($request));

        $exact = $count === true || $count === 'exact';
        $total = $count === false ? null : $this->total($builder, $exact ? 'exact' : (string) $count);
        if ($exact && $total !== null && $window->offset > 0 && $window->offset >= $total) {
            throw RestException::rangeNotSatisfiable($window->offset, $total);
        }

        $builder->offset($window->offset);
        if ($window->limit !== null) {
            $builder->limit($window->limit);
        }
        $entities = $builder->get();

        if ($perRowView) {
            $entities = $entities->filter(fn (Model $entity): bool => $gateway->allows('show', $entity))->values();
            $total = $total === null ? null : $entities->count();
        }

        $this->guardHook($gateway->afterIndex($request, $entities));
        $gateway->guardRelations($entities, $relations);
        $gateway->backToPrimary($entities);

        return new ReadResult($entities, $window->offset, $total);
    }

    /**
     * Rows targeted by a PATCH or DELETE: the controller's index query with
     * the filters applied. Rows the caller may not view (policy `view`) are
     * left out, the way RLS hides rows outside a USING clause.
     */
    public function targets(Request $base, OrionGateway $gateway, RestQuery $query): Collection
    {
        if ($query->embedded !== []) {
            // Never ignored: the rows of a write are chosen by its filters.
            throw RestException::unsupported(
                'Filtering the rows to change on an embedded resource ("'.array_key_first($query->embedded).'")',
                'Filter on the columns of the table itself.',
            );
        }

        $request = $this->searchRequest($base, $gateway, $query, false);
        $compiled = $this->translator->compiledFilters($query, $gateway);
        $builder = $gateway->indexQuery($request, []);
        $this->compiler->apply($builder, $compiled);
        $this->finishOrdering($builder, $gateway, $query);

        if ($query->limit !== null) {
            $builder->offset($query->offset ?? 0)->limit($query->limit);
        }

        return $builder->get()
            ->filter(fn (Model $entity): bool => $gateway->allows('show', $entity))
            ->values();
    }

    /**
     * Embedded resources: `!inner` keeps the parent rows that have a
     * matching embedded row (`whereHas`, under the same filters), and the
     * filters, order and limit of an embed constrain its eager load, on top
     * of whatever constraint the controller already put on that relation.
     *
     * @param  Builder<*>|Relation<*, *, *>  $query
     * @param  list<EmbedPlan>  $plans
     */
    private function constrain(Builder|Relation $query, array $plans): void
    {
        $this->requireInner($query, $plans);

        foreach ($plans as $plan) {
            if (! $plan->constrains()) {
                continue;
            }

            $existing = $query->getEagerLoads()[$plan->relation] ?? null;

            $query->with([$plan->relation => function (Relation $relation) use ($plan, $existing): void {
                if ($existing instanceof Closure) {
                    $existing($relation);
                }
                $this->compiler->apply($relation, $plan->filters);

                $related = $relation->getRelated();
                foreach ($plan->order as $term) {
                    $column = $relation->getQuery()->getGrammar()->wrap($related->qualifyColumn($term->column));
                    if ($term->nulls !== null) {
                        // NULLS FIRST / LAST, said with a boolean sort key.
                        $relation->orderBy(new SqlFragment("({$column} is null)"), $term->nulls === 'first' ? 'desc' : 'asc');
                    }
                    $relation->orderBy(new SqlFragment($column), $term->direction);
                }
                if ($plan->limit !== null) {
                    // On a to-many relation Eloquent limits per parent row.
                    $relation->limit($plan->limit);
                }

                $this->constrain($relation, $plan->children);
            }]);
        }
    }

    /**
     * @param  Builder<*>|Relation<*, *, *>  $query
     * @param  list<EmbedPlan>  $plans
     */
    private function requireInner(Builder|Relation $query, array $plans): void
    {
        foreach ($plans as $plan) {
            if (! $plan->inner) {
                continue;
            }

            $query->whereHas($plan->relation, function (Builder $related) use ($plan): void {
                $this->compiler->apply($related, $plan->filters);
                $this->requireInner($related, $plan->children);
            });
        }
    }

    /**
     * `Prefer: count=`. Both estimates are computed on the query itself,
     * with its bindings and under the caller's role: nothing a policy
     * hides is counted.
     *
     * @param  Builder<*>  $builder
     * @param  'exact'|'planned'|'estimated'|string  $mode
     */
    private function total(Builder $builder, string $mode): int
    {
        $exact = fn (): int => (clone $builder)->toBase()->getCountForPagination();

        if ($mode === 'planned') {
            return $this->plannedRows($builder) ?? $exact();
        }

        $max = config('rest.max_rows');
        if ($mode !== 'estimated' || $max === null || (int) $max <= 0) {
            return $exact();
        }

        // Exact while cheap: at most max_rows + 1 rows are counted.
        $bounded = (clone $builder)->toBase()->reorder()->select(new SqlFragment('1'))->limit((int) $max + 1);
        $counted = (int) $bounded->newQuery()->fromSub($bounded, 'counted')->count();
        if ($counted <= (int) $max) {
            return $counted;
        }

        return max($counted, $this->plannedRows($builder) ?? $exact());
    }

    /**
     * Rows the planner expects the query to return, read from
     * `EXPLAIN (FORMAT JSON)`: the statement is planned, not run. null when
     * the driver has no such plan or the plan cannot be read.
     *
     * @param  Builder<*>  $builder
     */
    private function plannedRows(Builder $builder): ?int
    {
        $base = (clone $builder)->toBase()->reorder();
        $connection = $base->getConnection();

        if (! $connection instanceof Connection || $connection->getDriverName() !== 'pgsql') {
            return null;
        }

        $plan = $connection->selectOne('explain (format json) '.$base->toSql(), $base->getBindings());
        $json = $plan === null ? null : (array_values((array) $plan)[0] ?? null);
        $decoded = is_string($json) ? json_decode($json, true) : null;
        $rows = is_array($decoded) ? ($decoded[0]['Plan']['Plan Rows'] ?? null) : null;

        return is_numeric($rows) ? (int) $rows : null;
    }

    private function searchRequest(Request $base, OrionGateway $gateway, RestQuery $query, bool $withIncludes): OrionRequest
    {
        return $this->requests->make($base, $gateway, 'search', 'POST', array_filter([
            'filters' => $this->translator->filters($query, $gateway),
            'sort' => $this->translator->sort($query, $gateway),
            'includes' => $withIncludes ? $this->translator->includes($query, $gateway) : [],
        ]));
    }

    /**
     * Listing needs the `viewAny` ability. A caller without it may still read
     * rows addressed by key (`?id=eq.5`), each one checked against `view`
     * like Orion's show endpoint does.
     *
     * @return bool true when rows must be checked one by one
     */
    private function authorizeListing(OrionGateway $gateway, RestQuery $query): bool
    {
        try {
            $gateway->authorize('index', get_class($gateway->model()));

            return false;
        } catch (AuthorizationException $exception) {
            if ($this->pinsKey($gateway, $query)) {
                return true;
            }

            throw $exception;
        }
    }

    private function pinsKey(OrionGateway $gateway, RestQuery $query): bool
    {
        foreach ($query->filters->children as $child) {
            if ($child instanceof Condition
                && ! $child->negated
                && in_array($child->operator, ['eq', 'in'], true)
                && in_array($child->column, $gateway->keyColumns(), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Adds NULLS FIRST/LAST to the orders Orion produced (Orion only knows
     * asc/desc), then the primary key as a tie-breaker so that pages are
     * stable.
     */
    private function finishOrdering(Builder $builder, OrionGateway $gateway, RestQuery $query): void
    {
        $base = $builder->getQuery();
        $table = $gateway->model()->getTable();
        $orders = $base->orders ?? [];

        foreach ($query->order as $term) {
            if ($term->nulls === null) {
                continue;
            }
            $column = "{$table}.{$term->column}";
            foreach ($orders as $index => $order) {
                if (($order['column'] ?? null) === $column && ($order['direction'] ?? null) === $term->direction) {
                    $orders[$index] = [
                        'type' => 'Raw',
                        'sql' => $base->getGrammar()->wrap($column).' '.$term->direction.' nulls '.$term->nulls,
                    ];
                    break;
                }
            }
        }
        $base->orders = $orders === [] ? null : $orders;

        $primaryKey = $gateway->model()->getQualifiedKeyName();
        $alreadyOrdered = collect($orders)->contains(fn (array $order): bool => ($order['column'] ?? null) === $primaryKey);
        if (! $alreadyOrdered) {
            $builder->orderBy($primaryKey);
        }
    }

    private function guardHook(mixed $hookResult): void
    {
        if ($hookResult instanceof Response) {
            throw new HookResponded($hookResult);
        }
    }
}
