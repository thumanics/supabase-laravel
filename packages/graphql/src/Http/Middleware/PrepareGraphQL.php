<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Nuwave\Lighthouse\Schema\SchemaBuilder;
use SupabaseLaravel\GraphQL\Http\TableAccess;
use Symfony\Component\HttpFoundation\Response;

/**
 * Runs after the authentication stack and BEFORE the Row Level Security
 * middleware, while the connection still acts as the owner of the tables:
 *
 *  - evaluates the Data API's authenticated stack for the caller (see
 *    TableAccess), like /rest/v1 does before `rls`;
 *  - loads the schema, which reads information_schema when it is not
 *    cached: under the `anon`/`authenticated` roles the catalogue only
 *    lists what those roles may use;
 *  - refuses a batch of operations larger than `graphql.max_batch`.
 */
class PrepareGraphQL
{
    public function __construct(
        private readonly TableAccess $access,
        private readonly SchemaBuilder $schema,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        /** @var array<array-key, mixed> $body */
        $body = $request->json()->all();

        if ($body !== [] && array_is_list($body) && count($body) > max(1, (int) config('graphql.max_batch', 1))) {
            return new JsonResponse(['errors' => [['message' => 'Too many operations in one request.', 'extensions' => ['status' => 400]]]], 400);
        }

        $this->access->evaluate($request);
        $this->schema->schema();

        return $next($request);
    }
}
