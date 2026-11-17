<?php

namespace SupabaseLaravel\Rest\Orion;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;
use Orion\Contracts\ParamsValidator;
use Orion\Contracts\QueryBuilder;
use Orion\Http\Controllers\BaseController;
use Orion\Http\Requests\Request as OrionRequest;
use Orion\Http\Rules\WhitelistedField;
use SupabaseLaravel\Rest\Registry\ResourceDefinition;

/**
 * The only place that talks to an Orion controller.
 *
 * Public Orion API is used where it exists (authorize, store, update,
 * destroy, components and their setters). The few protected steps the Data
 * API must reuse so that controller customisations keep applying
 * (buildIndexFetchQuery, beforeIndex/afterIndex hooks, keyName,
 * resolveAbility) are invoked through a closure bound to the controller.
 * Tested against tailflow/laravel-orion 2.23.
 */
class OrionGateway
{
    private Model $model;

    /** Read replica the index query runs on, null for the model's own connection. */
    private ?Connection $readConnection = null;

    public function __construct(
        private readonly BaseController $controller,
        public readonly ResourceDefinition $definition,
    ) {
        $modelClass = $controller->resolveResourceModelClass();
        $this->model = new $modelClass;
        $this->extendWhitelists();
    }

    public function controller(): BaseController
    {
        return $this->controller;
    }

    public function model(): Model
    {
        return $this->model;
    }

    public function table(): string
    {
        return $this->definition->table;
    }

    /**
     * Column used by Orion to address one row (`/api/categories/{slug}`).
     */
    public function keyName(): string
    {
        return $this->call('keyName');
    }

    /**
     * Primary key and Orion key: always filterable and sortable, since Orion
     * already addresses rows by them.
     *
     * @return list<string>
     */
    public function keyColumns(): array
    {
        return array_values(array_unique([$this->model->getKeyName(), $this->keyName()]));
    }

    /**
     * @return list<string>
     */
    public function filterableBy(): array
    {
        return array_values(array_unique([...$this->controller->filterableBy(), ...$this->keyColumns()]));
    }

    /**
     * @return list<string>
     */
    public function sortableBy(): array
    {
        return array_values(array_unique([...$this->controller->sortableBy(), ...$this->keyColumns()]));
    }

    /**
     * @return list<string>
     */
    public function includableBy(): array
    {
        return array_values(array_unique([...$this->controller->includes(), ...$this->controller->alwaysIncludes()]));
    }

    public function isFilterable(string $column): bool
    {
        return (new WhitelistedField($this->filterableBy()))->passes('field', $column);
    }

    public function isSortable(string $column): bool
    {
        return (new WhitelistedField($this->sortableBy()))->passes('field', $column);
    }

    /**
     * Same matching rules as Orion's RelationsResolver::requestedRelations().
     */
    public function isIncludable(string $path): bool
    {
        $allowed = $this->includableBy();
        if (in_array('*', $allowed, true) || in_array($path, $allowed, true)) {
            return true;
        }

        $prefix = '';
        foreach (explode('.', $path) as $segment) {
            $prefix .= $segment.'.';
            if (in_array($prefix.'*', $allowed, true)) {
                return true;
            }
        }

        return false;
    }

    public function maxLimit(): ?int
    {
        return $this->controller->maxLimit();
    }

    /**
     * @return class-string<OrionRequest>
     */
    public function requestClass(): string
    {
        return $this->controller->getRequest();
    }

    /**
     * @return class-string
     */
    public function resourceClass(): string
    {
        return $this->controller->getResource();
    }

    /**
     * Runs the controller's policy check for a resource action
     * (`index`, `show`, `update`...), mapped through its ability map.
     *
     * @throws AuthorizationException
     */
    public function authorize(string $action, mixed $arguments): void
    {
        $this->controller->authorize($this->call('resolveAbility', $action), $arguments);
    }

    public function allows(string $action, mixed $arguments): bool
    {
        try {
            $this->authorize($action, $arguments);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /**
     * @return list<string>
     */
    public function requestedRelations(OrionRequest $request): array
    {
        return array_values($this->controller->getRelationsResolver()->requestedRelations($request));
    }

    /**
     * The controller's own index query: scoping, Orion filters, sorting and
     * includes taken from the request.
     *
     * @param  list<string>  $relations
     */
    public function indexQuery(OrionRequest $request, array $relations): Builder
    {
        $builder = $this->call('buildIndexFetchQuery', $request, $relations);

        if ($this->readConnection !== null) {
            // The controller built the query from its model (scopes, filters,
            // includes): the statement and the eager loads of the builder's
            // model move to the replica, nothing else of the request does.
            $builder->getModel()->setConnection($this->readConnection->getName());
            $query = $builder->getQuery();
            $query->connection = $this->readConnection;
            $query->grammar = $this->readConnection->getQueryGrammar();
            $query->processor = $this->readConnection->getPostProcessor();
        }

        return $builder;
    }

    /**
     * Sends the index query to a read replica (TablePipeline, safe reads
     * only), inside a transaction that carries the request's security
     * context there.
     */
    public function readFrom(?Connection $connection): void
    {
        $this->readConnection = $connection;
    }

    /**
     * Rows read from the replica go back to the model's own connection
     * once fetched, with the relations loaded along: whatever is lazily
     * loaded from them later (a resource, a policy, a resolver) runs on the
     * primary, under the security context of the request, never on the
     * replica outside of the transaction that mirrored it.
     *
     * @param  iterable<mixed>  $entities
     */
    public function backToPrimary(iterable $entities): void
    {
        if ($this->readConnection === null) {
            return;
        }

        $replica = $this->readConnection->getName();
        $primary = $this->model->getConnectionName();
        $seen = [];
        $pending = [$entities];

        while (($batch = array_pop($pending)) !== null) {
            foreach ($batch as $entity) {
                if (! $entity instanceof Model || isset($seen[spl_object_id($entity)])) {
                    continue;
                }
                $seen[spl_object_id($entity)] = true;

                if ($entity->getConnectionName() === $replica) {
                    $entity->setConnection($primary);
                }
                foreach ($entity->getRelations() as $related) {
                    $pending[] = is_iterable($related) ? $related : [$related];
                }
            }
        }
    }

    public function beforeIndex(OrionRequest $request): mixed
    {
        return $this->call('beforeIndex', $request);
    }

    public function afterIndex(OrionRequest $request, Collection $entities): mixed
    {
        return $this->call('afterIndex', $request, $entities);
    }

    /**
     * @param  list<string>  $relations
     */
    public function guardRelations(Collection $entities, array $relations): void
    {
        $this->controller->getRelationsResolver()->guardRelationsForCollection($entities, $relations);
    }

    public function store(OrionRequest $request): mixed
    {
        return $this->controller->store($request);
    }

    public function update(OrionRequest $request, int|string $key): mixed
    {
        return $this->controller->update($request, $key);
    }

    public function destroy(OrionRequest $request, int|string $key): mixed
    {
        return $this->controller->destroy($request, $key);
    }

    /**
     * Orion builds its params validator from filterableBy()/sortableBy() in
     * the controller constructor. Rebuild it (and the query builder holding
     * it) through Orion's public setters so key columns are accepted too.
     */
    private function extendWhitelists(): void
    {
        $paramsValidator = App::makeWith(ParamsValidator::class, [
            'exposedScopes' => $this->controller->exposedScopes(),
            'filterableBy' => $this->filterableBy(),
            'sortableBy' => $this->sortableBy(),
            'aggregatableBy' => $this->controller->aggregates(),
            'includableBy' => $this->includableBy(),
        ]);

        $this->controller->setParamsValidator($paramsValidator);
        $this->controller->setQueryBuilder(App::makeWith(QueryBuilder::class, [
            'resourceModelClass' => $this->controller->getModel(),
            'paramsValidator' => $paramsValidator,
            'relationsResolver' => $this->controller->getRelationsResolver(),
            'searchBuilder' => $this->controller->getSearchBuilder(),
            'intermediateMode' => false,
        ]));
    }

    private function call(string $method, mixed ...$arguments): mixed
    {
        return (fn (mixed ...$arguments): mixed => $this->{$method}(...$arguments))->call($this->controller, ...$arguments);
    }
}
