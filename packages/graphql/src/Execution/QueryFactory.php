<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Execution;

use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Query\Condition;
use SupabaseLaravel\Rest\Query\LogicGroup;
use SupabaseLaravel\Rest\Query\OrderTerm;
use SupabaseLaravel\Rest\Query\RestQuery;
use SupabaseLaravel\Rest\Query\SelectField;

/**
 * GraphQL arguments to the Data API's parsed query (what its parser builds
 * from a PostgREST query string): `filter` becomes the tree of conditions,
 * `orderBy` the order terms, `first`/`offset` the window. The Data API then
 * checks every column against the schema and the controller's whitelists.
 */
class QueryFactory
{
    private const DIRECTIONS = [
        'AscNullsFirst' => ['asc', 'first'],
        'AscNullsLast' => ['asc', 'last'],
        'DescNullsFirst' => ['desc', 'first'],
        'DescNullsLast' => ['desc', 'last'],
    ];

    /**
     * @param  array<string, mixed>|null  $filter  value of a `{Table}Filter`
     * @param  list<array<string, string|null>>  $orderBy  value of `[{Table}OrderBy!]`
     * @param  list<Condition>  $conditions  extra top-level conditions (key lookups, relation joins)
     */
    public function make(?array $filter = null, array $orderBy = [], ?int $limit = null, ?int $offset = null, array $conditions = []): RestQuery
    {
        $filters = $this->group($filter ?? []);

        return new RestQuery(
            select: [new SelectField('*')],
            filters: new LogicGroup('and', [...$conditions, ...$filters->children]),
            order: $this->order($orderBy),
            limit: $limit,
            offset: $offset,
        );
    }

    /**
     * Columns of one filter object are combined with AND, like the
     * operators given for one column.
     *
     * @param  array<string, mixed>  $filter
     */
    private function group(array $filter): LogicGroup
    {
        $children = [];
        foreach ($filter as $key => $value) {
            if ($value === null) {
                continue;
            }

            if ($key === 'and' || $key === 'or') {
                $nested = array_map(fn (array $item): Condition|LogicGroup => $this->nested($item, $key), array_values((array) $value));
                if ($key === 'and') {
                    foreach ($nested as $item) {
                        array_push($children, ...($item instanceof LogicGroup ? $item->children : [$item]));
                    }
                } elseif ($nested !== []) {
                    $children[] = count($nested) === 1 ? $nested[0] : new LogicGroup($key, $nested);
                }
            } elseif ($key === 'not') {
                $inner = $this->nested((array) $value, $key);
                $children[] = $inner instanceof Condition ? $inner->negate() : new LogicGroup('and', $inner->children, true);
            } else {
                foreach ((array) $value as $operator => $operand) {
                    if ($operand !== null) {
                        $children[] = $this->condition($key, (string) $operator, $operand);
                    }
                }
            }
        }

        return new LogicGroup('and', $children);
    }

    /**
     * A filter inside `and`, `or` or `not`. An empty one would match every
     * row (and turn `filter: {or: [{}]}` into an unfiltered update or
     * delete): it is refused. A single condition is returned bare, so that
     * the nesting seen by the Data API (`orion.search.max_nested_depth`) is
     * the one of the equivalent `or=(...)` query string.
     *
     * @param  array<string, mixed>  $filter
     */
    private function nested(array $filter, string $operator): Condition|LogicGroup
    {
        $group = $this->group($filter);
        if ($group->isEmpty()) {
            throw RestException::parse("An empty filter is not allowed inside \"{$operator}\".");
        }

        return count($group->children) === 1 ? $group->children[0] : $group;
    }

    private function condition(string $column, string $operator, mixed $operand): Condition
    {
        return match ($operator) {
            'is' => new Condition($column, 'is', null, $operand === 'NOT_NULL'),
            'in' => new Condition($column, 'in', array_values(array_map(fn (mixed $item): string => self::text($item), (array) $operand))),
            default => new Condition($column, $operator, self::text($operand)),
        };
    }

    /**
     * @param  list<array<string, string|null>>  $orderBy
     * @return list<OrderTerm>
     */
    private function order(array $orderBy): array
    {
        $terms = [];
        foreach ($orderBy as $item) {
            foreach ($item as $column => $direction) {
                if ($direction === null) {
                    continue;
                }
                [$way, $nulls] = self::DIRECTIONS[$direction] ?? throw RestException::parse("Unknown order direction \"{$direction}\".");
                $terms[] = new OrderTerm($column, $way, $nulls);
            }
        }

        return $terms;
    }

    /**
     * Operands travel as text, like in a PostgREST query string.
     */
    private static function text(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return is_scalar($value) ? (string) $value : (string) json_encode($value);
    }
}
