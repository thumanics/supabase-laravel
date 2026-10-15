<?php

namespace SupabaseLaravel\Rest\Orion;

use Illuminate\Auth\Access\AuthorizationException;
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
        return $this->call('buildIndexFetchQuery', $request, $relations);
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
