<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Http\Middleware;

use Closure;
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
 *    lists what those roles may use.
 */
class PrepareGraphQL
{
    public function __construct(
        private readonly TableAccess $access,
        private readonly SchemaBuilder $schema,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $this->access->evaluate($request);
        $this->schema->schema();

        return $next($request);
    }
}
