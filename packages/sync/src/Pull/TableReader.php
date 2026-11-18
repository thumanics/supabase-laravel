<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Pull;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\ErrorTranslator;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Http\TablePipeline;
use SupabaseLaravel\Rest\Operations\Reader;
use SupabaseLaravel\Rest\Operations\Window;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Orion\OrionRequestFactory;
use SupabaseLaravel\Rest\Query\Condition;
use SupabaseLaravel\Rest\Query\LogicGroup;
use SupabaseLaravel\Rest\Query\OrderTerm;
use SupabaseLaravel\Rest\Query\RestQuery;
use SupabaseLaravel\Rest\Query\SelectField;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use SupabaseLaravel\Rest\Support\Representation;
use SupabaseLaravel\Sync\Source\Sources;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Reads the rows of a synchronised table exactly as `GET /rest/v1/{table}`
 * would for the caller: the registry decides whether the table exists, the
 * Data API's TablePipeline (table middleware, one transaction), Reader
 * (Orion policies, the controller's own index query, Row Level Security
 * under the caller's role) and Representation (the API resource: hidden
 * columns stay hidden, computed ones appear).
 *
 * The reads always run on the primary database: the request that reaches the
 * pipeline carries `Prefer: read=primary`, so a lagging replica can never
 * hide a row behind a cursor that has already moved on.
 */
class TableReader
{
    public function __construct(
        private readonly ResourceRegistry $registry,
        private readonly TablePipeline $pipeline,
        private readonly Reader $reader,
        private readonly Representation $representation,
        private readonly OrionRequestFactory $requests,
        private readonly ErrorTranslator $translator,
        private readonly Sources $sources,
    ) {}

    /**
     * Runs the Data API's own listing authorization of the table (policy
     * `viewAny`, the table's middleware) for the caller, whatever the page
     * holds: a caller who may not list the table gets nothing about it, not
     * even tombstones.
     *
     * @throws RestException
     */
    public function assertMayList(Request $base, string $table, string $keyColumn): void
    {
        if (($source = $this->sources->for($table)) !== null) {
            $source->assertMayList($base);

            return;
        }

        $this->run($base, $table, $keyColumn, function (Request $request, OrionGateway $gateway): bool {
            $gateway->authorize('index', get_class($gateway->model()));

            return true;
        });
    }

    /**
     * The rows with these keys the caller may see now. A key that is missing
     * from the answer is a row that was deleted, or that the caller does not
     * see (any more).
     *
     * @param  list<string>  $keys
     * @return array<string, array<string, mixed>> row by key (as text), in the order the database returned them
     */
    public function byKeys(Request $base, string $table, string $keyColumn, array $keys): array
    {
        if ($keys === []) {
            return [];
        }

        if (($source = $this->sources->for($table)) !== null) {
            return $source->byKeys($base, $keys);
        }

        return $this->run($base, $table, $keyColumn, function (Request $request, OrionGateway $gateway) use ($keyColumn, $keys): array {
            $found = [];
            foreach (array_chunk($keys, max(1, $this->pageCap($gateway))) as $part) {
                $query = new RestQuery(
                    select: [new SelectField('*')],
                    filters: new LogicGroup('and', [new Condition($keyColumn, 'in', $part)]),
                    order: [new OrderTerm($keyColumn)],
                );

                $result = $this->reader->select($request, $gateway, $query, new Window(0, count($part)), false);
                $found += $this->render($request, $gateway, $keyColumn, $result->entities);
            }

            return $found;
        });
    }

    /**
     * One page of a table by primary key: the rows after `$after`, at most
     * `$limit` of them.
     *
     * @return array{rows: array<string, array<string, mixed>>, more: bool}
     */
    public function page(Request $base, string $table, string $keyColumn, ?string $after, int $limit): array
    {
        if (($source = $this->sources->for($table)) !== null) {
            return $source->page($base, $after, $limit);
        }

        return $this->run($base, $table, $keyColumn, function (Request $request, OrionGateway $gateway) use ($keyColumn, $after, $limit): array {
            // One more than the page, to know whether rows follow; the
            // controller's own cap on a read can only lower the page.
            $size = max(1, min($limit, $this->pageCap($gateway) - 1));
            $query = new RestQuery(
                select: [new SelectField('*')],
                filters: new LogicGroup('and', $after === null ? [] : [new Condition($keyColumn, 'gt', $after)]),
                order: [new OrderTerm($keyColumn)],
            );

            $entities = $this->reader->select($request, $gateway, $query, new Window(0, $size + 1), false)->entities;
            $more = $entities->count() > $size;

            return ['rows' => $this->render($request, $gateway, $keyColumn, $more ? $entities->take($size) : $entities), 'more' => $more];
        });
    }

    /**
     * @template T
     *
     * @param  callable(Request, OrionGateway): T  $operation
     * @return T
     *
     * @throws RestException
     */
    private function run(Request $base, string $table, string $keyColumn, callable $operation): mixed
    {
        $definition = $this->registry->find($table) ?? throw RestException::tableNotFound($table);
        $request = $this->readRequest($base);
        $done = false;
        $result = null;

        $response = $this->pipeline->run($request, $definition, function (OrionGateway $gateway) use ($operation, $request, $keyColumn, &$done, &$result): Response {
            if ($gateway->model()->getKeyName() !== $keyColumn) {
                throw new RestException(500, 'SYNC003', 'The primary key of the model is not the one the journal records.', "Model key [{$gateway->model()->getKeyName()}], journal key [{$keyColumn}].");
            }

            $result = $operation($request, $gateway);
            $done = true;

            return new JsonResponse(null, 200);
        });

        // The pipeline renders what the operation threw (after rolling its
        // transaction back): translate it like the `rest.errors` middleware.
        $exception = property_exists($response, 'exception') ? $response->exception : null;
        if ($exception instanceof Throwable) {
            throw $this->translator->fromThrowable($exception, $base->user() !== null);
        }
        if ($response->getStatusCode() >= 400) {
            throw $this->translator->fromResponse($response);
        }
        if (! $done) {
            // A hook of the table answered in place of the read.
            throw new RestException(500, 'SYNC004', 'A hook of the table answered instead of the read.');
        }

        /** @var T $result */
        return $result;
    }

    /**
     * The caller's request with nothing of the pull's own query string, as a
     * read of the primary.
     */
    private function readRequest(Request $base): Request
    {
        $request = $base->duplicate([], []);
        $request->setMethod('GET');
        $request->server->set('REQUEST_METHOD', 'GET');
        $request->server->set('QUERY_STRING', '');
        $request->setJson($request->request);

        $request->headers->remove('Range');
        $request->headers->set('Prefer', 'read=primary');

        return $request;
    }

    /**
     * Rows a single read may return: the controller's cap and `rest.max_rows`.
     */
    private function pageCap(OrionGateway $gateway): int
    {
        $caps = array_filter(
            [$gateway->maxLimit(), (int) config('rest.max_rows', 0)],
            static fn (?int $cap): bool => $cap !== null && $cap > 0,
        );

        return $caps === [] ? PHP_INT_MAX - 1 : min($caps);
    }

    /**
     * @param  Collection<int, Model>  $entities
     * @return array<string, array<string, mixed>>
     */
    private function render(Request $request, OrionGateway $gateway, string $keyColumn, Collection $entities): array
    {
        $entities = $entities->values();
        $rows = $this->representation->rows(
            $entities,
            [new SelectField('*')],
            $gateway->resourceClass(),
            $this->requests->forSerialization($request),
        );

        $byKey = [];
        foreach ($entities as $index => $entity) {
            $row = $rows[$index] ?? [];
            $key = (string) $entity->getKey();
            // A resource that leaves its key out: the client needs it to store the row.
            $row[$keyColumn] ??= $entity->getKey();
            $byKey[$key] = $row;
        }

        return $byKey;
    }
}
