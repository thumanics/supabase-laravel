<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laragraph\Utils\RequestParser;
use Nuwave\Lighthouse\Schema\SchemaBuilder;
use SupabaseLaravel\GraphQL\Http\TableAccess;
use SupabaseLaravel\Rest\Replica\ReadReplica;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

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
        private readonly ReadReplica $replica,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Counted the way the server itself reads the request (JSON, form or
        // multipart `operations`), so no other shape of body gets a batch in.
        try {
            $operations = (new RequestParser)->parseRequest($request);
        } catch (Throwable) {
            $operations = null;
        }

        if (is_array($operations) && count($operations) > max(1, (int) config('graphql.max_batch', 1))) {
            return new JsonResponse(['errors' => [['message' => 'Too many operations in one request.', 'extensions' => ['status' => 400]]]], 400);
        }

        $this->access->evaluate($request);
        $this->schema->schema();

        // In debug only: `X-Read-From`, where the reads of the request ran.
        return $this->replica->describe($request, $next($request));
    }
}
