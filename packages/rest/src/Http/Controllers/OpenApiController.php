<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Http\PrivateRouteGates;
use SupabaseLaravel\Rest\OpenApi\OpenApiGenerator;
use SupabaseLaravel\Rest\Schema\ExposedSchema;

/**
 * `GET /rest/v1/`: the OpenAPI document, like PostgREST's root endpoint in
 * its default `openapi-mode = follow-privileges`: only the tables the caller
 * may list appear (anonymous callers: tables marked `public` whose policy
 * lets guests list them). A signed-in caller counts as authenticated only
 * when it passes the gates of the private table routes (`rest.auth_middleware`,
 * see PrivateRouteGates): an account whose email is not verified yet sees
 * the public tables only, as their routes are all it may call.
 * `rest.openapi_mode = disabled` turns it off.
 *
 * Source: https://docs.postgrest.org/en/stable/references/api/openapi.html
 */
class OpenApiController
{
    public function __construct(
        private readonly ExposedSchema $schema,
        private readonly OpenApiGenerator $generator,
        private readonly PrivateRouteGates $gates,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        if (config('rest.openapi_mode', 'follow-privileges') !== 'follow-privileges') {
            throw new RestException(404, 'PT404', 'Not Found', null, 'The OpenAPI document is disabled (rest.openapi_mode).');
        }

        $document = $this->generator->generate(
            $this->schema->visibleTables($this->gates->pass($request)),
            url(trim((string) config('rest.prefix', 'rest/v1'), '/')),
            config('app.name', 'Laravel').' Data API',
        );

        return new JsonResponse($document, 200, [
            'Content-Type' => OpenApiGenerator::MEDIA_TYPE.'; charset=utf-8',
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
