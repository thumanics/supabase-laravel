<?php

namespace SupabaseLaravel\Rls\Eloquent;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\Grammar;
use Illuminate\Database\Query\Processors\Processor;

/**
 * The query builder of a model whose table has secret columns
 * (`rls.grants.secret_columns`), returned by its newBaseQueryBuilder():
 *
 *     protected function newBaseQueryBuilder(): Builder
 *     {
 *         return PermittedColumnsQuery::forModel($this);
 *     }
 *
 * Under the role of an RLS context that may not read some columns of the
 * table (see PermittedColumns), `*` and `{table}.*` become the list of the
 * columns the role reads, since PostgreSQL refuses a `select *` that names
 * a column the role may not read. Outside a context, under the service role
 * and for the connection role nothing changes; the columns left out are
 * simply not loaded (`password` is null on a user read under such a role,
 * as it must be there). Where Eloquent asks for every column:
 *
 *  - the default projection (get, find, first, refresh, fresh, the eager
 *    loads, the restoration of a queued model) and `exists()`, rewritten
 *    when the statement is compiled;
 *  - an explicit `select('*')` / `select('users.*')`, rewritten right away:
 *    the existence subqueries of whereHas() / has() are compiled by the
 *    outer query, never by this builder.
 *
 * `*` alone becomes bare column names while the query has no join (they
 * resolve to this table, also inside a subquery or under the alias of a
 * self relation), qualified names otherwise. A builder of another table
 * (newQuery(), a subquery) is a plain one.
 */
class PermittedColumnsQuery extends Builder
{
    public function __construct(
        ConnectionInterface $connection,
        ?Grammar $grammar = null,
        ?Processor $processor = null,
        private readonly ?string $guardedTable = null,
    ) {
        parent::__construct($connection, $grammar, $processor);
    }

    public static function forModel(Model $model): self
    {
        $connection = $model->getConnection();

        return new self($connection, $connection->getQueryGrammar(), $connection->getPostProcessor(), $model->getTable());
    }

    /**
     * @param  mixed  $columns
     * @return $this
     */
    public function select($columns = ['*']): static
    {
        parent::select(is_array($columns) ? $columns : func_get_args());

        $this->columns = $this->permitted($this->columns ?? []);

        return $this;
    }

    public function toSql(): string
    {
        return $this->withPermittedColumns(fn (): string => parent::toSql());
    }

    public function exists(): bool
    {
        return $this->withPermittedColumns(fn (): bool => parent::exists());
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function withPermittedColumns(Closure $callback): mixed
    {
        if ($this->aggregate !== null) {
            return $callback();
        }

        $original = $this->columns;
        $columns = $this->permitted($original ?? ['*']);

        if ($columns === ($original ?? ['*'])) {
            return $callback();
        }

        $this->columns = $columns;

        try {
            return $callback();
        } finally {
            $this->columns = $original;
        }
    }

    /**
     * @param  array<int|string, mixed>  $columns
     * @return array<int|string, mixed>
     */
    private function permitted(array $columns): array
    {
        if ($this->guardedTable === null || ! is_string($this->from)) {
            return $columns;
        }

        [$table, $alias] = $this->fromParts($this->from);

        if ($table !== $this->guardedTable) {
            return $columns;
        }

        $readable = null;
        $permitted = [];

        foreach ($columns as $key => $column) {
            $prefix = match (true) {
                $column === '*' => empty($this->joins) ? '' : ($alias ?? $table),
                $column === $table.'.*' => $table,
                $alias !== null && $column === $alias.'.*' => $alias,
                default => null,
            };

            if ($prefix === null) {
                $permitted[$key] = $column;

                continue;
            }

            $readable ??= Container::getInstance()->make(PermittedColumns::class)->of($this->connection, $table) ?? [];

            if ($readable === []) {
                $permitted[$key] = $column;

                continue;
            }

            foreach ($readable as $name) {
                $permitted[] = $prefix === '' ? $name : $prefix.'.'.$name;
            }
        }

        return $permitted;
    }

    /**
     * `users` or `users as alias`.
     *
     * @return array{0: string, 1: string|null}
     */
    private function fromParts(string $from): array
    {
        if (preg_match('/^\s*(\S+)\s+as\s+(\S+)\s*$/i', $from, $matches) === 1) {
            return [$matches[1], $matches[2]];
        }

        return [trim($from), null];
    }
}
