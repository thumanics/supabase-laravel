<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Query;

use Closure;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Query\Builder as QueryBuilder;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Rpc\SqlFragment;

/**
 * Applies filters to a query without Orion: the ones that use an operator
 * Orion does not know (arrays, jsonb, ranges, full text, regular
 * expressions), the filters of an embedded resource and those of the rows
 * a function returns.
 *
 * The caller has checked every column against the schema and the
 * whitelists. A column reaches the SQL through the grammar (quoted
 * identifier), a value only ever as a bound parameter: PostgreSQL gives it
 * the type of the column it is compared with (`tags @> $1` reads `{a,b}`
 * as a text[], an int4range or a jsonb alike).
 */
class FilterCompiler
{
    /**
     * Comparison operator of each basic PostgREST operator, plain and
     * negated (the pairs Orion uses for the filters it applies itself).
     */
    public const COMPARISONS = [
        'eq' => ['=', '!='],
        'neq' => ['!=', '='],
        'gt' => ['>', '<='],
        'gte' => ['>=', '<'],
        'lt' => ['<', '>='],
        'lte' => ['<=', '>'],
        'like' => ['like', 'not like'],
        'ilike' => ['ilike', 'not ilike'],
    ];

    /** `column <operator> ?` */
    private const BINARY = [
        'cs' => '@>',
        'cd' => '<@',
        'ov' => '&&',
        'sl' => '<<',
        'sr' => '>>',
        'nxr' => '&<',
        'nxl' => '&>',
        'adj' => '-|-',
        'match' => '~',
        'imatch' => '~*',
        'isdistinct' => 'is distinct from',
    ];

    /**
     * Longest regular expression `match` / `imatch` accept: PostgreSQL runs
     * the client's pattern on every candidate row, and the cost of a pattern
     * grows with its size (`rest.statement_timeout_ms` bounds the rest).
     */
    public const MAX_PATTERN_LENGTH = 256;

    /** `column @@ <function>([config,] ?)` */
    private const TEXT_SEARCH = [
        'fts' => 'to_tsquery',
        'plfts' => 'plainto_tsquery',
        'phfts' => 'phraseto_tsquery',
        'wfts' => 'websearch_to_tsquery',
    ];

    /**
     * Adds the nodes to the query, ANDed with what it already holds.
     *
     * @param  EloquentBuilder<*>|QueryBuilder|Relation<*, *, *>  $query
     * @param  list<Condition|LogicGroup>  $nodes  normalized: negations on the leaves only
     * @param  (Closure(string): string)|null  $qualify  column name to `table.column`; null: the table of the query's model
     */
    public function apply(EloquentBuilder|QueryBuilder|Relation $query, array $nodes, ?Closure $qualify = null): void
    {
        if ($nodes === []) {
            return;
        }

        if ($qualify === null) {
            if ($query instanceof QueryBuilder) {
                $qualify = static fn (string $column): string => $column;
            } else {
                // Inside a `whereHas` of a self-relation the model carries
                // the alias Eloquent gave the table.
                $model = $query instanceof Relation ? $query->getRelated() : $query->getModel();
                $qualify = static fn (string $column): string => $model->qualifyColumn($column);
            }
        }

        // One closed group, so that an `or` never escapes into the query.
        $query->where(function (EloquentBuilder|QueryBuilder $nested) use ($nodes, $qualify): void {
            foreach ($nodes as $node) {
                $this->add($nested, $node, 'and', $qualify);
            }
        });
    }

    /**
     * Refuses a logic tree deeper than Orion allows for its own filters
     * (`orion.search.max_nested_depth`).
     *
     * @param  list<Condition|LogicGroup>  $nodes
     */
    public function assertDepth(array $nodes): void
    {
        $max = (int) config('orion.search.max_nested_depth', 1);

        foreach ($nodes as $node) {
            if ($node instanceof LogicGroup && $node->depth() > $max) {
                throw RestException::parse(
                    "Max nested depth {$max} is exceeded",
                    'Logical operators are nested deeper than orion.search.max_nested_depth allows.',
                );
            }
        }
    }

    /**
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  'and'|'or'  $boolean
     * @param  Closure(string): string  $qualify
     */
    private function add(EloquentBuilder|QueryBuilder $query, Condition|LogicGroup $node, string $boolean, Closure $qualify): void
    {
        if ($node instanceof LogicGroup) {
            if ($node->isEmpty()) {
                return;
            }

            $query->where(function (EloquentBuilder|QueryBuilder $nested) use ($node, $qualify): void {
                foreach ($node->children as $child) {
                    $this->add($nested, $child, $node->type, $qualify);
                }
            }, null, null, $boolean);

            return;
        }

        $column = $qualify($node->column);
        $value = $node->value;

        if (isset(self::COMPARISONS[$node->operator])) {
            if (in_array($node->operator, ['like', 'ilike'], true) && is_string($value)) {
                $value = str_replace('*', '%', $value);
            }
            $query->where($column, self::COMPARISONS[$node->operator][$node->negated ? 1 : 0], $value, $boolean);

            return;
        }

        if ($node->operator === 'is') {
            if ($value === null) {
                $query->whereNull($column, $boolean, $node->negated);
            } else {
                $query->where($column, $node->negated ? '!=' : '=', $value, $boolean);
            }

            return;
        }

        if ($node->operator === 'in') {
            $this->addIn($query, $column, is_array($value) ? $value : [], $node->negated, $boolean);

            return;
        }

        [$sql, $bindings] = $this->expression($query->getGrammar()->wrap($column), $node);
        $query->whereRaw(new SqlFragment($node->negated ? "not ({$sql})" : $sql), $bindings, $boolean);
    }

    /**
     * `in.(a,null)`: a NULL of the list matches the rows where the column
     * is NULL, which SQL's IN never does.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     * @param  list<string|null>  $values
     * @param  'and'|'or'  $boolean
     */
    private function addIn(EloquentBuilder|QueryBuilder $query, string $column, array $values, bool $negated, string $boolean): void
    {
        $known = array_values(array_filter($values, static fn (?string $value): bool => $value !== null));

        if (count($known) === count($values)) {
            $query->whereIn($column, $known, $boolean, $negated);

            return;
        }

        $query->where(function (EloquentBuilder|QueryBuilder $nested) use ($column, $known, $negated): void {
            if ($negated) {
                $nested->whereNotNull($column)->whereNotIn($column, $known);
            } else {
                $nested->whereNull($column)->orWhereIn($column, $known);
            }
        }, null, null, $boolean);
    }

    /**
     * @return array{0: string, 1: list<mixed>} SQL with `?` placeholders and its bindings
     */
    private function expression(string $wrapped, Condition $condition): array
    {
        $value = is_string($condition->value) ? $condition->value : '';

        if (isset(self::TEXT_SEARCH[$condition->operator])) {
            $function = self::TEXT_SEARCH[$condition->operator];

            return $condition->config === null
                ? ["{$wrapped} @@ {$function}(?)", [$value]]
                : ["{$wrapped} @@ {$function}(cast(? as regconfig), ?)", [$condition->config, $value]];
        }

        $operator = self::BINARY[$condition->operator]
            ?? throw RestException::unsupported('The "'.$condition->operator.'" filter operator');

        if (in_array($condition->operator, ['match', 'imatch'], true) && mb_strlen($value) > self::MAX_PATTERN_LENGTH) {
            throw RestException::parse(
                'The regular expression of "'.$condition->operator.'" is too long',
                'A pattern holds at most '.self::MAX_PATTERN_LENGTH.' characters.',
            );
        }

        return ["{$wrapped} {$operator} ?", [$value]];
    }
}
