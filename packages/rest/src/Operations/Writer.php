<?php

namespace SupabaseLaravel\Rest\Operations;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;
use SupabaseLaravel\Rest\Exceptions\HookResponded;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Http\Preferences;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Orion\OrionRequestFactory;
use SupabaseLaravel\Rest\Orion\PendingKey;
use SupabaseLaravel\Rest\Query\Condition;
use SupabaseLaravel\Rest\Query\OrionTranslator;
use SupabaseLaravel\Rest\Query\RestQuery;
use Symfony\Component\HttpFoundation\Response;

/**
 * Writes rows one by one through the controller's Orion actions (store,
 * update, destroy), so Form Request validation, policies and every hook run
 * exactly as on /api. The caller wraps the whole request in one transaction:
 * a failing row rolls the others back, like a single PostgREST statement.
 */
class Writer
{
    public function __construct(
        private readonly OrionRequestFactory $requests,
        private readonly OrionTranslator $translator,
        private readonly Reader $reader,
    ) {}

    /**
     * POST: insert, or upsert with `Prefer: resolution=...` (+ `on_conflict`).
     *
     * @param  list<array<string, mixed>>  $rows
     */
    public function insert(Request $base, OrionGateway $gateway, RestQuery $query, array $rows, Preferences $preferences): Collection
    {
        if ($query->columns !== null) {
            $this->translator->assertColumnsExist($gateway, $query->columns);
        }

        $resolution = $preferences->resolution();
        $conflictColumns = $query->onConflict ?? [$gateway->model()->getKeyName()];
        if ($resolution !== null) {
            $this->translator->assertColumnsExist($gateway, $conflictColumns);
        }

        $entities = new Collection;
        foreach ($rows as $row) {
            if ($query->columns !== null) {
                $row = Arr::only($row, $query->columns);
            }

            $existing = $resolution === null ? null : $this->findConflict($gateway, $row, $conflictColumns);
            if ($existing !== null) {
                if ($resolution === 'merge-duplicates') {
                    $this->push($entities, $this->updateEntity($base, $gateway, $existing, $row));
                }

                continue;
            }

            $this->push($entities, $this->storeEntity($base, $gateway, $row));
        }

        return $entities;
    }

    /**
     * POST of ONE row whose primary key the caller chose (a reserved id, a uuid
     * made on the device): the values go through the same Form Request, policy
     * and hooks as `insert()`, the key is set just before the INSERT (never
     * taken from the values) and an existing row with that key is an error,
     * never an overwrite.
     *
     * @param  array<string, mixed>  $row
     */
    public function insertWithKey(Request $base, OrionGateway $gateway, array $row, int|string $key): ?Model
    {
        return PendingKey::using($gateway->model(), $key, fn (): ?Model => $this->storeEntity($base, $gateway, $row));
    }

    /**
     * PATCH: update every row matched by the filters.
     *
     * @param  array<string, mixed>  $values
     */
    public function update(Request $base, OrionGateway $gateway, RestQuery $query, array $values, Preferences $preferences): Collection
    {
        if (! $query->hasFilters()) {
            throw RestException::whereClauseRequired('UPDATE');
        }

        $targets = $this->targets($base, $gateway, $query, $preferences);

        $entities = new Collection;
        foreach ($targets as $target) {
            $this->push($entities, $this->updateEntity($base, $gateway, $target, $values));
        }

        return $entities;
    }

    /**
     * PUT, PostgREST's single row upsert: the filters are exactly
     * `key=eq.value`, the body carries the same key. The row is updated
     * when the caller can see it (Orion `update`: validation, policy,
     * hooks), inserted with that key otherwise (Orion `store`). A row that
     * exists but that the caller may not see is never overwritten: the
     * insert fails on the key (409, 23505).
     *
     * Unlike PostgREST, a column missing from the body keeps its value on
     * an existing row: the write goes through the same Form Request as PATCH.
     *
     * @param  array<int|string, mixed>  $values
     * @return Collection<int, Model>
     */
    public function put(Request $base, OrionGateway $gateway, RestQuery $query, array $values): Collection
    {
        if ($query->limit !== null || $query->offset !== null) {
            throw RestException::putRange();
        }

        $keyName = $gateway->model()->getKeyName();
        $filters = $query->filters->children;
        $filter = $filters[0] ?? null;
        if (count($filters) !== 1 || $query->embedded !== []
            || ! $filter instanceof Condition || $filter->column !== $keyName
            || $filter->operator !== 'eq' || $filter->negated || ! is_string($filter->value)) {
            throw RestException::putFilters($keyName);
        }

        $sent = $values[$keyName] ?? null;
        if (! (is_int($sent) || is_string($sent)) || (string) $sent !== $filter->value) {
            throw RestException::putKeyMismatch();
        }
        $key = $sent;
        unset($values[$keyName]);
        /** @var array<string, mixed> $values */
        $entities = new Collection;

        $existing = $this->reader->targets($base, $gateway, $query)->first();
        $this->push($entities, $existing !== null
            ? $this->updateEntity($base, $gateway, $existing, $values)
            : $this->insertWithKey($base, $gateway, $values, $key));

        return $entities;
    }

    /**
     * DELETE: delete every row matched by the filters; returns them as they
     * were (with the requested embeds loaded beforehand).
     *
     * @param  list<string>  $embeds
     */
    public function delete(Request $base, OrionGateway $gateway, RestQuery $query, Preferences $preferences, array $embeds): Collection
    {
        if (! $query->hasFilters()) {
            throw RestException::whereClauseRequired('DELETE');
        }

        $targets = $this->targets($base, $gateway, $query, $preferences);
        if ($embeds !== []) {
            $targets->loadMissing($embeds);
        }

        foreach ($targets as $target) {
            $key = $target->getAttribute($gateway->keyName());
            $request = $this->requests->make($base, $gateway, 'destroy', 'DELETE', [], $key);
            $this->entityFrom($gateway->destroy($request, $key));
        }

        return $targets;
    }

    private function targets(Request $base, OrionGateway $gateway, RestQuery $query, Preferences $preferences): Collection
    {
        $targets = $this->reader->targets($base, $gateway, $query);

        $max = $preferences->maxAffected();
        if ($max !== null && $targets->count() > $max) {
            throw RestException::maxAffectedExceeded($targets->count(), $max);
        }

        return $targets;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function storeEntity(Request $base, OrionGateway $gateway, array $row): ?Model
    {
        $request = $this->requests->make($base, $gateway, 'store', 'POST', $row);

        return $this->entityFrom($gateway->store($request));
    }

    /**
     * @param  array<string, mixed>  $values
     */
    private function updateEntity(Request $base, OrionGateway $gateway, Model $target, array $values): ?Model
    {
        $key = $target->getAttribute($gateway->keyName());
        $request = $this->requests->make($base, $gateway, 'update', 'PATCH', $values, $key);

        return $this->entityFrom($gateway->update($request, $key)) ?? $target->fresh();
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  list<string>  $columns
     */
    private function findConflict(OrionGateway $gateway, array $row, array $columns): ?Model
    {
        $criteria = [];
        foreach ($columns as $column) {
            if (! array_key_exists($column, $row)) {
                return null;
            }
            $criteria[$column] = $row[$column];
        }

        return $gateway->model()->newQuery()->where($criteria)->first();
    }

    /**
     * The entity behind an Orion action result. A hook may answer with its
     * own response instead: an error aborts the request (and rolls back),
     * a success leaves no entity to represent.
     */
    private function entityFrom(mixed $result): ?Model
    {
        if ($result instanceof JsonResource && $result->resource instanceof Model) {
            return $result->resource;
        }

        if ($result instanceof Response && $result->getStatusCode() >= 400) {
            throw new HookResponded($result);
        }

        return null;
    }

    private function push(Collection $entities, ?Model $entity): void
    {
        if ($entity !== null) {
            $entities->push($entity);
        }
    }
}
