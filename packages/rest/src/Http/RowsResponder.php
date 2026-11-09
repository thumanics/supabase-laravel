<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Http;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Orion\OrionRequestFactory;
use SupabaseLaravel\Rest\Query\RestQuery;
use SupabaseLaravel\Rest\Support\Representation;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rows to a JSON response: the API resource and `select=` projection of
 * Representation, then a plain array, or one object when the caller asked
 * for `application/vnd.pgrst.object+json` (406 unless exactly one row).
 */
class RowsResponder
{
    public const OBJECT_MEDIA_TYPE = 'application/vnd.pgrst.object+json';

    public function __construct(
        private readonly OrionRequestFactory $requests,
        private readonly Representation $representation,
    ) {}

    /**
     * @param  Collection<int, Model>  $entities
     * @param  array<string, string>  $headers
     * @param  array<string, Closure(Model): mixed>  $computed  columns added to every row before `select=` applies
     */
    public function respond(Request $request, OrionGateway $gateway, RestQuery $query, Collection $entities, int $status, array $headers = [], array $computed = []): Response
    {
        $rows = $this->representation->rows(
            $entities,
            $query->select,
            $gateway->resourceClass(),
            $this->requests->forSerialization($request),
            $computed,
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
}
