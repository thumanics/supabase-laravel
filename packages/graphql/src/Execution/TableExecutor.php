<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Execution;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\GraphQL\Exceptions\GraphQLError;
use SupabaseLaravel\GraphQL\Http\TableAccess;
use SupabaseLaravel\Rest\Exceptions\ErrorTranslator;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Http\Preferences;
use SupabaseLaravel\Rest\Http\TablePipeline;
use SupabaseLaravel\Rest\Operations\Reader;
use SupabaseLaravel\Rest\Operations\Window;
use SupabaseLaravel\Rest\Operations\Writer;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Orion\OrionRequestFactory;
use SupabaseLaravel\Rest\Query\RestQuery;
use SupabaseLaravel\Rest\Query\SelectField;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use SupabaseLaravel\Rest\Replica\ReadRouting;
use SupabaseLaravel\Rest\Support\Representation;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Runs one operation on one exposed table exactly as /rest/v1 would: the
 * registry decides whether the table exists, TableAccess whether the caller
 * passed its middleware stack, then the Data API's TablePipeline (table
 * middleware, one transaction), Reader and Writer (Orion policies, Form
 * Requests, hooks, whitelists) and Representation (the API resource) do the
 * work. Whatever they refuse comes back as a GraphQLError carrying the
 * PostgREST error.
 */
class TableExecutor
{
    public function __construct(
        private readonly ResourceRegistry $registry,
        private readonly TableAccess $access,
        private readonly TablePipeline $pipeline,
        private readonly Reader $reader,
        private readonly Writer $writer,
        private readonly Representation $representation,
        private readonly OrionRequestFactory $requests,
        private readonly ErrorTranslator $translator,
    ) {}

    /**
     * Reads the slice `$query->offset`/`$query->limit`, capped like a GET
     * on /rest/v1 (the controller's maxLimit(), `rest.max_rows`) and by
     * `$cap`.
     *
     * @param  bool  $probe  read one row more to tell whether rows follow the slice
     */
    public function read(Request $base, string $table, RestQuery $query, bool $count = false, bool $probe = false, ?int $cap = null): Page
    {
        return $this->run($base, $table, 'GET', [], function (Request $request, OrionGateway $gateway) use ($query, $count, $probe, $cap): Page {
            $maxRows = config('rest.max_rows');
            $window = Window::resolve($request, $query, $gateway->maxLimit(), $maxRows === null ? null : (int) $maxRows, $cap);
            $limit = $window->limit;
            $slice = $probe && $limit !== null ? new Window($window->offset, $limit + 1) : $window;

            try {
                $result = $this->reader->select($request, $gateway, $query, $slice, $count);
                $entities = $result->entities;
                $total = $result->total;
            } catch (RestException $exception) {
                // An offset beyond the last row is an empty page here, not a 416.
                if ($exception->errorCode !== 'PGRST103') {
                    throw $exception;
                }
                $entities = new Collection;
                $total = $this->reader->select($request, $gateway, $query, new Window(0, $limit), true)->total;
            }

            $hasMore = $probe && $limit !== null && $entities->count() > $limit;

            return new Page(
                $this->rows($request, $gateway, $hasMore ? $entities->take($limit) : $entities),
                $window->offset,
                $total,
                $hasMore,
            );
        }) ?? new Page([], $query->offset ?? 0, $count ? 0 : null, false);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<Row>
     */
    public function insert(Request $base, string $table, RestQuery $query, array $rows): array
    {
        return $this->run($base, $table, 'POST', ['return' => 'representation'], fn (Request $request, OrionGateway $gateway, Preferences $preferences): array => $this->rows(
            $request,
            $gateway,
            $this->writer->insert($request, $gateway, $query, $rows, $preferences),
        )) ?? [];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<Row>
     */
    public function update(Request $base, string $table, RestQuery $query, array $values, int $atMost): array
    {
        return $this->run($base, $table, 'PATCH', self::affecting($atMost), fn (Request $request, OrionGateway $gateway, Preferences $preferences): array => $this->rows(
            $request,
            $gateway,
            $this->writer->update($request, $gateway, $query, $values, $preferences),
        )) ?? [];
    }

    /**
     * @return list<Row> the deleted rows, as they were
     */
    public function delete(Request $base, string $table, RestQuery $query, int $atMost): array
    {
        return $this->run($base, $table, 'DELETE', self::affecting($atMost), function (Request $request, OrionGateway $gateway, Preferences $preferences) use ($query): array {
            $targets = $this->writer->delete($request, $gateway, $query, $preferences, []);

            return $this->rows($request, $gateway, $targets);
        }) ?? [];
    }

    /**
     * @template TResult
     *
     * @param  array<string, string>  $prefer  the `Prefer` header an equivalent /rest/v1 request would carry
     * @param  Closure(Request, OrionGateway, Preferences): TResult  $operation
     * @return TResult|null null when a middleware or a hook of the table answered in place of the operation
     *
     * @throws GraphQLError
     */
    private function run(Request $base, string $table, string $method, array $prefer, Closure $operation): mixed
    {
        $definition = $this->registry->find($table) ?? throw new GraphQLError(RestException::tableNotFound($table));
        $this->access->authorize($base, $definition);

        $request = $this->restRequest($base, $method, $prefer);
        $result = null;

        try {
            $response = $this->pipeline->run($request, $definition, function (OrionGateway $gateway, RestQuery $ignored, Preferences $preferences) use ($operation, $request, &$result): Response {
                $result = $operation($request, $gateway, $preferences);

                return new JsonResponse(null, 200);
            });
        } catch (Throwable $exception) {
            throw new GraphQLError($this->translator->fromThrowable($exception, $base->user() !== null));
        }

        // The pipeline renders what the operation threw (after rolling its
        // transaction back): translate it like the `rest.errors` middleware.
        $exception = property_exists($response, 'exception') ? $response->exception : null;
        if ($exception instanceof Throwable) {
            throw new GraphQLError($this->translator->fromThrowable($exception, $base->user() !== null));
        }
        if ($response->getStatusCode() >= 400) {
            throw new GraphQLError($this->translator->fromResponse($response));
        }

        return $result;
    }

    /**
     * The request the Data API's services see: the caller's request (user,
     * session, headers) with the method of the equivalent /rest/v1 call and
     * nothing of the GraphQL payload (no query string, body, `Prefer` or
     * `Range` header of its own).
     *
     * @param  array<string, string>  $prefer
     */
    private function restRequest(Request $base, string $method, array $prefer): Request
    {
        // Shared with the copy: a mutation's writes keep the reads of the
        // same request on the primary, and the opt-out of the caller
        // (`Prefer: read=primary`) is read before the header is replaced.
        ReadRouting::of($base);

        $request = $base->duplicate([], []);
        $request->setMethod($method);
        $request->server->set('REQUEST_METHOD', $method);
        $request->server->set('QUERY_STRING', '');
        $request->setJson($request->request);

        $request->headers->remove('Range');
        $request->headers->remove('Prefer');
        if ($prefer !== []) {
            $request->headers->set('Prefer', implode(', ', array_map(
                fn (string $name, string $value): string => "{$name}={$value}",
                array_keys($prefer),
                $prefer,
            )));
        }

        return $request;
    }

    /**
     * @param  Collection<int, Model>  $entities
     * @return list<Row>
     */
    private function rows(Request $request, OrionGateway $gateway, Collection $entities): array
    {
        $entities = $entities->values();
        $attributes = $this->representation->rows(
            $entities,
            [new SelectField('*')],
            $gateway->resourceClass(),
            $this->requests->forSerialization($request),
        );

        $rows = [];
        foreach ($entities as $index => $entity) {
            $rows[] = new Row($entity, $attributes[$index] ?? []);
        }

        return $rows;
    }

    /**
     * @return array<string, string>
     */
    private static function affecting(int $atMost): array
    {
        return ['return' => 'representation', 'max-affected' => (string) max(0, $atMost)];
    }
}
