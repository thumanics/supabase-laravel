<?php

namespace SupabaseLaravel\Rest\Http\Controllers;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\MiddlewareNameResolver;
use Illuminate\Routing\Pipeline;
use Illuminate\Routing\Router;
use SupabaseLaravel\Rest\Exceptions\HookResponded;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Http\Preferences;
use SupabaseLaravel\Rest\Operations\Reader;
use SupabaseLaravel\Rest\Operations\Window;
use SupabaseLaravel\Rest\Operations\Writer;
use SupabaseLaravel\Rest\Orion\GatewayFactory;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Orion\OrionRequestFactory;
use SupabaseLaravel\Rest\Query\OrionTranslator;
use SupabaseLaravel\Rest\Query\QueryStringParser;
use SupabaseLaravel\Rest\Query\RestQuery;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use SupabaseLaravel\Rest\Support\Representation;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/rest/v1/{table}`: GET/HEAD (select), POST (insert/upsert), PATCH
 * (update) and DELETE, in the PostgREST dialect spoken by supabase-js.
 */
class RestController
{
    private const OBJECT_MEDIA_TYPE = 'application/vnd.pgrst.object+json';

    public function __construct(
        private readonly Container $container,
        private readonly ResourceRegistry $registry,
        private readonly GatewayFactory $gateways,
        private readonly QueryStringParser $parser,
        private readonly OrionTranslator $translator,
        private readonly OrionRequestFactory $requests,
        private readonly Representation $representation,
        private readonly Reader $reader,
        private readonly Writer $writer,
    ) {}

    public function read(Request $request, string $table): Response
    {
        return $this->handle($request, $table, function (OrionGateway $gateway, RestQuery $query, Preferences $preferences) use ($request): Response {
            $maxRows = config('rest.max_rows');
            $window = Window::resolve($request, $query, $gateway->maxLimit(), $maxRows === null ? null : (int) $maxRows);
            $result = $this->reader->select($request, $gateway, $query, $window, $preferences->wantsCount());

            $status = $result->isPartial() ? 206 : 200;

            return $this->rowsResponse($request, $gateway, $query, $result->entities, $status, [
                'Content-Range' => $result->contentRange(),
            ], $preferences);
        });
    }

    public function insert(Request $request, string $table): Response
    {
        return $this->handle($request, $table, function (OrionGateway $gateway, RestQuery $query, Preferences $preferences) use ($request): Response {
            $embeds = $this->embeds($gateway, $query, $preferences);
            $entities = $this->writer->insert($request, $gateway, $query, $this->rows($request), $preferences);

            return $this->writeResponse($request, $gateway, $query, $entities, $preferences, 201, $embeds);
        });
    }

    public function update(Request $request, string $table): Response
    {
        return $this->handle($request, $table, function (OrionGateway $gateway, RestQuery $query, Preferences $preferences) use ($request): Response {
            $embeds = $this->embeds($gateway, $query, $preferences);
            $values = $this->body($request);
            if (array_is_list($values)) {
                throw RestException::invalidBody('PATCH expects one JSON object.');
            }
            $entities = $this->writer->update($request, $gateway, $query, $values, $preferences);

            return $this->writeResponse($request, $gateway, $query, $entities, $preferences, 200, $embeds);
        });
    }

    public function delete(Request $request, string $table): Response
    {
        return $this->handle($request, $table, function (OrionGateway $gateway, RestQuery $query, Preferences $preferences) use ($request): Response {
            $embeds = $this->embeds($gateway, $query, $preferences);
            $entities = $this->writer->delete($request, $gateway, $query, $preferences, $embeds);

            return $this->writeResponse($request, $gateway, $query, $entities, $preferences, 200, []);
        });
    }

    /**
     * Resolves the table, runs its extra middleware, then the operation in
     * one database transaction.
     *
     * @param  Closure(OrionGateway, RestQuery, Preferences): Response  $operation
     */
    private function handle(Request $request, string $table, Closure $operation): Response
    {
        $definition = $this->registry->find($table) ?? throw RestException::tableNotFound($table);

        return (new Pipeline($this->container))
            ->send($request)
            ->through($this->resolveMiddleware($definition->middleware))
            ->then(function (Request $request) use ($definition, $operation): Response {
                $gateway = $this->gateways->make($definition);
                $query = $this->parser->parse((string) $request->server->get('QUERY_STRING', ''));
                $preferences = Preferences::fromRequest($request);

                try {
                    $response = $gateway->model()->getConnection()->transaction(
                        fn (): Response => $operation($gateway, $query, $preferences),
                    );
                } catch (HookResponded $hook) {
                    if ($hook->response->getStatusCode() >= 400) {
                        throw $hook;
                    }

                    return $hook->response;
                }

                if ($applied = $preferences->applied()) {
                    $response->headers->set('Preference-Applied', $applied);
                }

                return $response;
            });
    }

    /**
     * Relations to embed in a write's representation, validated up front.
     *
     * @return list<string>
     */
    private function embeds(OrionGateway $gateway, RestQuery $query, Preferences $preferences): array
    {
        if (! $preferences->wantsRepresentation()) {
            return [];
        }

        return array_column($this->translator->includes($query, $gateway), 'relation');
    }

    /**
     * @param  list<string>  $embeds
     */
    private function writeResponse(Request $request, OrionGateway $gateway, RestQuery $query, Collection $entities, Preferences $preferences, int $status, array $embeds): Response
    {
        if (! $preferences->wantsRepresentation()) {
            return response()->noContent($status === 201 ? 201 : 204);
        }

        if ($embeds !== []) {
            $entities->loadMissing($embeds);
        }

        return $this->rowsResponse($request, $gateway, $query, $entities, $status, [], $preferences);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function rowsResponse(Request $request, OrionGateway $gateway, RestQuery $query, Collection $entities, int $status, array $headers, Preferences $preferences): Response
    {
        $rows = $this->representation->rows(
            $entities,
            $query->select,
            $gateway->resourceClass(),
            $this->requests->forSerialization($request),
        );

        if (str_contains((string) $request->headers->get('Accept'), self::OBJECT_MEDIA_TYPE)) {
            if (count($rows) !== 1) {
                throw RestException::notSingular(count($rows));
            }

            return new JsonResponse($rows[0], $status === 206 ? 200 : $status, $headers + [
                'Content-Type' => self::OBJECT_MEDIA_TYPE.'; charset=utf-8',
            ]);
        }

        return new JsonResponse($rows, $status, $headers);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(Request $request): array
    {
        $body = $this->body($request);
        $rows = array_is_list($body) ? $body : [$body];

        foreach ($rows as $row) {
            if (! is_array($row) || ($row !== [] && array_is_list($row))) {
                throw RestException::invalidBody('Expected a JSON object or an array of JSON objects.');
            }
        }

        return $rows;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function body(Request $request): array
    {
        $body = json_decode((string) $request->getContent(), true);
        if (! is_array($body) || $body === []) {
            throw RestException::invalidBody(json_last_error() === JSON_ERROR_NONE ? 'The body is empty.' : json_last_error_msg());
        }

        return $body;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function resolveMiddleware(array $names): array
    {
        $router = $this->container->make(Router::class);

        return collect($names)
            ->map(fn (string $name): array => (array) MiddlewareNameResolver::resolve($name, $router->getMiddleware(), $router->getMiddlewareGroups()))
            ->flatten()
            ->values()
            ->all();
    }
}
