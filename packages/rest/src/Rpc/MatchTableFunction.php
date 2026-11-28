<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Rpc;

use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Contracts\QueryEmbedder;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Http\Preferences;
use SupabaseLaravel\Rest\Http\RowsResponder;
use SupabaseLaravel\Rest\Operations\Reader;
use SupabaseLaravel\Rest\Operations\Window;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Query\RestQuery;
use SupabaseLaravel\Rest\Schema\VectorColumn;
use SupabaseLaravel\Rest\Support\SchemaInspector;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /rest/v1/rpc/match_{table}`: the rows of an exposed table ordered
 * by the similarity of their vector column with the query, the shape of
 * Supabase's `match_documents` function
 * (https://supabase.com/docs/guides/ai/semantic-search), served without a
 * SQL function: the table's own Orion pipeline (policy, scopes, filters of
 * the query string, `select=`, resource) plus
 *
 *   where <column> is not null [and similarity > match_threshold]
 *   order by <column> <op> query
 *   limit match_count
 *
 * under the `rls` middleware like every other request, so a row the
 * policies hide never matches. Every row carries a `similarity` column.
 */
class MatchTableFunction
{
    public const DEFAULT_COUNT = 10;

    public function __construct(
        private readonly Container $container,
        private readonly SchemaInspector $schema,
        private readonly Reader $reader,
        private readonly RowsResponder $responder,
    ) {}

    public function __invoke(Request $request, OrionGateway $gateway, RestQuery $query, Preferences $preferences, MatchArguments $arguments): Response
    {
        $function = 'match_'.$gateway->table();

        if ($query->order !== []) {
            throw RestException::unsupported('Ordering the rows of '.$function.' ("order")', 'Rows come ordered by similarity.');
        }

        $column = $this->column($gateway, $arguments, $function);
        $vector = $this->vector($gateway, $arguments, $column, $function);

        $maxRows = config('rest.max_rows');
        $sliced = new RestQuery($query->select, $query->filters, [], $arguments->matchCount ?? $query->limit ?? self::DEFAULT_COUNT, $query->offset, embedded: $query->embedded);
        $window = Window::resolve($request, $sliced, $gateway->maxLimit(), $maxRows === null ? null : (int) $maxRows);

        $table = $gateway->model()->getTable();
        $grammar = $gateway->model()->getConnection()->getQueryGrammar();
        $qualified = $grammar->wrap("{$table}.{$column->name}");
        $distance = "{$qualified} {$arguments->metric->operator()} cast(? as vector)";
        $similarity = $arguments->metric->similarity($distance);

        $result = $this->reader->select($request, $gateway, $sliced, $window, $preferences->count() ?? false, function (Builder $builder) use ($arguments, $table, $qualified, $distance, $similarity, $vector): void {
            $builder->select("{$table}.*")
                ->addSelect(new SqlFragment("{$similarity} as similarity"))
                ->addBinding([$vector], 'select')
                ->whereRaw(new SqlFragment("{$qualified} is not null"))
                ->orderBy(new SqlFragment($distance))
                ->addBinding([$vector], 'order');

            if ($arguments->matchThreshold !== null) {
                $builder->whereRaw(new SqlFragment("{$similarity} > ?"), [$vector, $arguments->matchThreshold]);
            }
        });

        return $this->responder->respond($request, $gateway, $query, $result->entities, $result->isPartial() ? 206 : 200, [
            'Content-Range' => $result->contentRange(),
        ], [
            'similarity' => fn (Model $entity): ?float => $entity->getAttribute('similarity') === null ? null : (float) $entity->getAttribute('similarity'),
        ]);
    }

    /**
     * The vector column to compare: `column`, or the only vector column of
     * the table. A table without one has no match_ function.
     */
    private function column(OrionGateway $gateway, MatchArguments $arguments, string $function): VectorColumn
    {
        $columns = $this->schema->vectorColumns($gateway->model());

        if ($columns === []) {
            throw RestException::functionNotFound($function, "The table '{$gateway->table()}' has no vector column (pgvector).");
        }

        if ($arguments->column !== null) {
            return $columns[$arguments->column]
                ?? throw RestException::invalidArguments($function, ['column' => ["'{$arguments->column}' is not a vector column of '{$gateway->table()}' (".implode(', ', array_keys($columns)).')']]);
        }

        if (count($columns) > 1) {
            throw RestException::invalidArguments($function, ['column' => ["'{$gateway->table()}' has several vector columns (".implode(', ', array_keys($columns)).'): pass `column`']]);
        }

        return reset($columns);
    }

    /**
     * The query vector as a pgvector literal, with the dimensions of the column.
     */
    private function vector(OrionGateway $gateway, MatchArguments $arguments, VectorColumn $column, string $function): string
    {
        $vector = $arguments->queryEmbedding;
        $argument = 'query_embedding';

        if ($vector === null) {
            $argument = 'query_text';
            if (! $this->container->bound(QueryEmbedder::class)) {
                throw new RestException(501, 'PT501', "query_text is not supported: no embedding provider is bound for {$function}", null, 'Install the vector package (SupabaseLaravel\\Rest\\Contracts\\QueryEmbedder) or pass query_embedding.');
            }
            $vector = $this->container->make(QueryEmbedder::class)->embed((string) $arguments->queryText, $gateway->table(), $column->name);
        }

        if ($column->dimensions !== null && count($vector) !== $column->dimensions) {
            throw new RestException(400, '22000', "expected {$column->dimensions} dimensions, not ".count($vector), (string) json_encode([$argument => ["{$gateway->table()}.{$column->name} is a vector({$column->dimensions})"]]));
        }

        return '['.implode(',', array_map(fn (float $value): string => (string) json_encode($value), $vector)).']';
    }
}
