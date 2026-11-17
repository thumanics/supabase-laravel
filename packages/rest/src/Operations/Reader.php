<?php

namespace SupabaseLaravel\Rest\Operations;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Orion\Http\Requests\Request as OrionRequest;
use SupabaseLaravel\Rest\Exceptions\HookResponded;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Orion\OrionRequestFactory;
use SupabaseLaravel\Rest\Query\Condition;
use SupabaseLaravel\Rest\Query\OrionTranslator;
use SupabaseLaravel\Rest\Query\RestQuery;
use Symfony\Component\HttpFoundation\Response;

/**
 * Reads rows through the controller's Orion "search" pipeline: policy
 * check, the controller's own index query (scopes, beforeFilterApplied...),
 * Orion filters/sort/includes, index hooks and relation guarding. Only the
 * slicing (limit/offset/count) is done here, Orion paginating by page.
 */
class Reader
{
    public function __construct(
        private readonly OrionRequestFactory $requests,
        private readonly OrionTranslator $translator,
    ) {}

    /**
     * @param  (Closure(Builder<Model>): void)|null  $tune  extra conditions, columns and ordering (applied before the `order=` terms and the key tie-breaker), e.g. a similarity search
     */
    public function select(Request $base, OrionGateway $gateway, RestQuery $query, Window $window, bool $count, ?Closure $tune = null): ReadResult
    {
        $request = $this->searchRequest($base, $gateway, $query, true);
        $perRowView = $this->authorizeListing($gateway, $query);

        $relations = $gateway->requestedRelations($request);
        $builder = $gateway->indexQuery($request, $relations);
        if ($tune !== null) {
            $tune($builder);
        }
        $this->finishOrdering($builder, $gateway, $query);

        $this->guardHook($gateway->beforeIndex($request));

        $total = $count ? (clone $builder)->toBase()->getCountForPagination() : null;
        if ($total !== null && $window->offset > 0 && $window->offset >= $total) {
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
        $request = $this->searchRequest($base, $gateway, $query, false);
        $builder = $gateway->indexQuery($request, []);
        $this->finishOrdering($builder, $gateway, $query);

        if ($query->limit !== null) {
            $builder->offset($query->offset ?? 0)->limit($query->limit);
        }

        return $builder->get()
            ->filter(fn (Model $entity): bool => $gateway->allows('show', $entity))
            ->values();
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
