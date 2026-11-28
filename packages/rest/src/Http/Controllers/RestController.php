<?php

namespace SupabaseLaravel\Rest\Http\Controllers;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Http\Preferences;
use SupabaseLaravel\Rest\Http\Profile;
use SupabaseLaravel\Rest\Http\RowsResponder;
use SupabaseLaravel\Rest\Http\TablePipeline;
use SupabaseLaravel\Rest\Operations\Reader;
use SupabaseLaravel\Rest\Operations\Window;
use SupabaseLaravel\Rest\Operations\Writer;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Query\OrionTranslator;
use SupabaseLaravel\Rest\Query\RestQuery;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/rest/v1/{table}`: GET/HEAD (select), POST (insert/upsert), PATCH
 * (update), PUT (single row upsert) and DELETE, in the PostgREST dialect
 * spoken by supabase-js.
 */
class RestController
{
    public function __construct(
        private readonly ResourceRegistry $registry,
        private readonly TablePipeline $pipeline,
        private readonly OrionTranslator $translator,
        private readonly RowsResponder $responder,
        private readonly Reader $reader,
        private readonly Writer $writer,
    ) {}

    public function read(Request $request, string $table): Response
    {
        return $this->handle($request, $table, function (OrionGateway $gateway, RestQuery $query, Preferences $preferences) use ($request): Response {
            $maxRows = config('rest.max_rows');
            $window = Window::resolve($request, $query, $gateway->maxLimit(), $maxRows === null ? null : (int) $maxRows);
            $result = $this->reader->select($request, $gateway, $query, $window, $preferences->count() ?? false);

            $status = $result->isPartial() ? 206 : 200;

            return $this->responder->respond($request, $gateway, $query, $result->entities, $status, [
                'Content-Range' => $result->contentRange(),
            ]);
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

    /**
     * PUT: the row addressed by `?key=eq.value` is updated, or inserted
     * with that key when it does not exist.
     */
    public function replace(Request $request, string $table): Response
    {
        return $this->handle($request, $table, function (OrionGateway $gateway, RestQuery $query, Preferences $preferences) use ($request): Response {
            $embeds = $this->embeds($gateway, $query, $preferences);
            $values = $this->body($request);
            if (array_is_list($values)) {
                throw RestException::invalidBody('PUT expects one JSON object.');
            }
            $entities = $this->writer->put($request, $gateway, $query, $values);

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
        $profile = Profile::fromRequest($request);
        $definition = $this->registry->find($table);
        if ($definition === null || ! $profile->serves($definition->schema)) {
            throw RestException::tableNotFound($table, $profile->schema);
        }

        return $profile->describe($this->pipeline->run($request, $definition, $operation));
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
            $response = response()->noContent($status === 201 ? 201 : 204);

            // `return=headers-only`: where the one inserted row can be read.
            if ($status === 201 && $preferences->wantsHeadersOnly() && $entities->count() === 1) {
                $key = $gateway->model()->getKeyName();
                $response->headers->set('Location', '/'.trim((string) config('rest.prefix', 'rest/v1'), '/').'/'.$gateway->table().'?'.$key.'=eq.'.rawurlencode((string) $entities->first()?->getAttribute($key)));
            }

            return $response;
        }

        if ($embeds !== []) {
            $entities->loadMissing($embeds);
        }

        return $this->responder->respond($request, $gateway, $query, $entities, $status);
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
}
