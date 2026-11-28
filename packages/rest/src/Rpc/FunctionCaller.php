<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Rpc;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Http\RowsResponder;
use SupabaseLaravel\Rest\Operations\Window;
use SupabaseLaravel\Rest\Query\Condition;
use SupabaseLaravel\Rest\Query\FilterCompiler;
use SupabaseLaravel\Rest\Query\LogicGroup;
use SupabaseLaravel\Rest\Query\OrderTerm;
use SupabaseLaravel\Rest\Query\RestQuery;
use SupabaseLaravel\Rest\Support\StatementTimeout;
use Symfony\Component\HttpFoundation\Response;

/**
 * Calls a function declared in `rest.functions`, PostgREST's RPC
 * (https://docs.postgrest.org/en/stable/references/api/functions.html).
 *
 * Security:
 *  - the statement runs on the application's connection inside the
 *    transaction of the `rls` middleware, so under the role of the caller
 *    (`anon` or `authenticated`) and with its claims: a SECURITY INVOKER
 *    function sees what Row Level Security lets that role see, and needs
 *    its EXECUTE privilege. A call that would run under the connection's
 *    own role (no role switched: no `rls` middleware, RLS disabled) is
 *    refused, unless the function says `'role_switch' => false`;
 *  - schema, function, argument and column names come from the
 *    configuration and go through the grammar (quoted identifiers);
 *  - every value is a bound parameter, the JSON keys of a projection too.
 *
 * The JSON of the result is built by PostgreSQL (`to_json`, `json_agg`)
 * and sent as is: numbers, booleans, nulls and nested values keep their
 * JSON type.
 */
class FunctionCaller
{
    private const ROWS = '_t';

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly FilterCompiler $compiler,
    ) {}

    /**
     * @param  array<string, mixed>  $arguments  by name, already checked against the definition
     * @param  string|null  $singleObject  `Prefer: params=single-object`: the JSON body, the function's only argument
     */
    public function call(Request $request, FunctionDefinition $function, string $schema, array $arguments, ?string $singleObject, RestQuery $query): Response
    {
        $connection = $this->db->connection();

        return $connection->transaction(function () use ($connection, $request, $function, $schema, $arguments, $singleObject, $query): Response {
            StatementTimeout::apply($connection);

            $this->assertRole($connection, $function, $schema);
            if ($request->isMethodSafe()) {
                $this->assertNotVolatile($connection, $function, $schema);
            }

            [$call, $bindings] = $this->invocation($connection, $function, $schema, $arguments, $singleObject);

            return match ($function->returns) {
                'void' => $this->void($connection, $call, $bindings, $function, $query),
                'setof' => $this->rows($connection, $request, $call, $bindings, $function, $query),
                default => $this->scalar($connection, $call, $bindings, $function, $query),
            };
        });
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array{0: string, 1: list<int|string|null>} `"schema"."function"("a" => ?, ...)` and its bindings
     */
    private function invocation(Connection $connection, FunctionDefinition $function, string $schema, array $arguments, ?string $singleObject): array
    {
        $grammar = $connection->getQueryGrammar();
        $name = $grammar->wrap($schema.'.'.$function->name);

        if ($singleObject !== null) {
            return ["{$name}(?)", [$singleObject]];
        }

        $placeholders = [];
        $bindings = [];
        foreach ($function->arguments as $argument => $type) {
            if (! array_key_exists($argument, $arguments)) {
                continue;
            }
            $placeholders[] = $grammar->wrap($argument).' => '.($type === null ? '?' : "cast(? as {$type})");
            $bindings[] = $this->bind($arguments[$argument], $type);
        }

        return [$name.'('.implode(', ', $placeholders).')', $bindings];
    }

    /**
     * @param  list<int|string|null>  $bindings
     */
    private function void(Connection $connection, string $call, array $bindings, FunctionDefinition $function, RestQuery $query): Response
    {
        $this->assertPlainQuery($function, $query);
        $connection->select("select {$call}", $bindings);

        return new HttpResponse('', 204);
    }

    /**
     * @param  list<int|string|null>  $bindings
     */
    private function scalar(Connection $connection, string $call, array $bindings, FunctionDefinition $function, RestQuery $query): Response
    {
        $this->assertPlainQuery($function, $query);
        $row = $connection->selectOne("select to_json({$call}) as result", $bindings);

        return $this->json(is_object($row) && is_string($row->result ?? null) ? $row->result : 'null');
    }

    /**
     * The rows of a set-returning function: `limit`, `offset` and `Range`
     * always apply (capped by `rest.max_rows`); `select=`, the filters and
     * `order=` apply to the columns the definition declares.
     *
     * @param  list<int|string|null>  $bindings
     */
    private function rows(Connection $connection, Request $request, string $call, array $bindings, FunctionDefinition $function, RestQuery $query): Response
    {
        $grammar = $connection->getQueryGrammar();
        $alias = $grammar->wrap(self::ROWS);
        $qualify = static fn (string $column): string => self::ROWS.'.'.$column;

        if ($query->embedded !== []) {
            throw RestException::unsupported("Embedding in the rows of {$function->name}");
        }

        [$projection, $projectionBindings] = $this->projection($connection, $function, $query);
        $inner = $connection->query()
            ->from(new SqlFragment("{$call} as {$alias}"))
            ->addBinding($bindings, 'from')
            ->select(new SqlFragment("{$projection} as r"))
            ->addBinding($projectionBindings, 'select');

        $filters = $query->filters->normalized()->children;
        $this->compiler->assertDepth($filters);
        $this->assertColumns($function, $this->filteredColumns($filters), 'Filtering');
        $this->compiler->apply($inner, $filters, $qualify);

        $this->assertColumns($function, array_map(static fn (OrderTerm $term): string => $term->column, $query->order), 'Ordering');
        foreach ($query->order as $term) {
            $column = $grammar->wrap($qualify($term->column));
            if ($term->nulls !== null) {
                $inner->orderBy(new SqlFragment("({$column} is null)"), $term->nulls === 'first' ? 'desc' : 'asc');
            }
            $inner->orderBy(new SqlFragment($column), $term->direction);
        }

        $maxRows = config('rest.max_rows');
        $window = Window::resolve($request, $query, $maxRows === null ? null : (int) $maxRows);
        $inner->offset($window->offset);
        if ($window->limit !== null) {
            $inner->limit($window->limit);
        }

        $row = $connection->query()
            ->fromSub($inner, '_s')
            ->selectRaw("coalesce(json_agg(_s.r), '[]'::json) as result")
            ->first();
        $json = is_object($row) && is_string($row->result ?? null) ? $row->result : '[]';

        if (str_contains((string) $request->headers->get('Accept'), RowsResponder::OBJECT_MEDIA_TYPE)) {
            $rows = (array) json_decode($json, true);
            if (count($rows) !== 1) {
                throw RestException::notSingular(count($rows));
            }

            return new JsonResponse($rows[0], 200, ['Content-Type' => RowsResponder::OBJECT_MEDIA_TYPE.'; charset=utf-8']);
        }

        return $this->json($json);
    }

    /**
     * `select=*` (default): each row as the function returns it. Named
     * columns (`select=id,label:name`): a JSON object of those columns.
     *
     * @return array{0: string, 1: list<string>}
     */
    private function projection(Connection $connection, FunctionDefinition $function, RestQuery $query): array
    {
        $grammar = $connection->getQueryGrammar();
        $columns = [];

        foreach ($query->select as $field) {
            if ($field->isEmbed()) {
                throw RestException::unsupported("Embedding in the rows of {$function->name} (\"{$field->name}\")");
            }
            if ($field->isStar()) {
                return [$grammar->wrap(self::ROWS), []];
            }
            $columns[$field->outputKey()] = $field->name;
        }

        $this->assertColumns($function, array_values($columns), 'Selecting');

        $pairs = [];
        $bindings = [];
        foreach ($columns as $key => $column) {
            $pairs[] = 'cast(? as text), '.$grammar->wrap(self::ROWS.'.'.$column);
            $bindings[] = (string) $key;
        }

        return ['json_build_object('.implode(', ', $pairs).')', $bindings];
    }

    /**
     * A function that returns one value takes arguments, nothing else.
     */
    private function assertPlainQuery(FunctionDefinition $function, RestQuery $query): void
    {
        if ($query->hasFilters() || $query->order !== [] || $query->embedded !== []) {
            throw RestException::unsupported(
                "Filtering or ordering the result of {$function->name}",
                "Only a function declared with 'returns' => 'setof' has rows to filter.",
            );
        }
    }

    /**
     * @param  list<string>  $columns
     */
    private function assertColumns(FunctionDefinition $function, array $columns, string $usage): void
    {
        if ($columns === []) {
            return;
        }

        if ($function->columns === []) {
            throw RestException::unsupported(
                "{$usage} the columns of {$function->name}",
                "Declare them: 'columns' => [...] of rest.functions.{$function->name}.",
            );
        }

        foreach ($columns as $column) {
            if (! in_array($column, $function->columns, true)) {
                throw RestException::columnNotFound($function->name, $column);
            }
        }
    }

    /**
     * @param  list<Condition|LogicGroup>  $nodes
     * @return list<string>
     */
    private function filteredColumns(array $nodes): array
    {
        $columns = [];
        foreach ($nodes as $node) {
            if ($node instanceof Condition) {
                $columns[] = $node->column;
            } else {
                array_push($columns, ...$this->filteredColumns($node->children));
            }
        }

        return $columns;
    }

    /**
     * The role of the statement must be the caller's, not the one the
     * application connects with (the owner of the tables, often more).
     */
    private function assertRole(Connection $connection, FunctionDefinition $function, string $schema): void
    {
        if (! $function->roleSwitch) {
            return;
        }

        $row = $connection->selectOne('select session_user <> current_user as switched');
        if (! is_object($row) || ! filter_var($row->switched ?? false, FILTER_VALIDATE_BOOLEAN)) {
            throw new RestException(
                403,
                '42501',
                "permission denied for function {$schema}.{$function->name}",
                'The request does not run under the role of the caller (anon or authenticated).',
                "Put the `rls` middleware in rest.rls_middleware, or set 'role_switch' => false on rest.functions.{$function->name} to let it run under the role of the connection.",
            );
        }
    }

    /**
     * GET and HEAD promise not to write. The configuration says the
     * function is stable or immutable; the catalogue must agree, for every
     * overload of that name.
     */
    private function assertNotVolatile(Connection $connection, FunctionDefinition $function, string $schema): void
    {
        $row = $connection->selectOne(<<<'SQL'
            select count(*) filter (where p.provolatile = 'v') as volatile
            from pg_catalog.pg_proc p
            join pg_catalog.pg_namespace n on n.oid = p.pronamespace
            where n.nspname = ? and p.proname = ?
            SQL, [$schema, $function->name]);

        if (is_object($row) && (int) ($row->volatile ?? 0) > 0) {
            throw RestException::functionVerb($function->name, "{$schema}.{$function->name} is VOLATILE in the database.");
        }
    }

    /**
     * A JSON argument as a parameter PostgreSQL reads as text and casts
     * to the type of the argument.
     */
    private function bind(mixed $value, ?string $type): int|string|null
    {
        if ($value === null || is_int($value) || is_string($value)) {
            return $value;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (! is_array($value)) {
            return (string) json_encode($value);
        }

        $json = $type !== null && preg_match('/^jsonb?$/i', $type) === 1;
        if (! $json && array_is_list($value) && ($type === null || str_ends_with($type, '[]'))) {
            return $this->arrayLiteral($value);
        }

        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * A JSON list as a PostgreSQL array literal: `{1,2}`, `{"a","b c"}`.
     *
     * @param  array<int|string, mixed>  $values
     */
    private function arrayLiteral(array $values): string
    {
        $items = [];
        foreach ($values as $value) {
            $items[] = match (true) {
                $value === null => 'NULL',
                is_bool($value) => $value ? 'true' : 'false',
                is_int($value), is_float($value) => (string) json_encode($value),
                is_array($value) && array_is_list($value) => $this->arrayLiteral($value),
                default => '"'.addcslashes(is_string($value) ? $value : (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), '"\\').'"',
            };
        }

        return '{'.implode(',', $items).'}';
    }

    private function json(string $json): Response
    {
        return new HttpResponse($json, 200, ['Content-Type' => 'application/json']);
    }
}
