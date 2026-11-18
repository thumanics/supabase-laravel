<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Sync\Reserve\ReservationService;

/**
 * `POST /sync/v1/reserve` with `{"table": "categories", "count": 50}`: a block
 * of identifiers for rows created offline. See ReservationService.
 */
class ReserveController
{
    private const NAME = '/^[A-Za-z_][A-Za-z0-9_]{0,62}$/';

    public function __construct(private readonly ReservationService $reservations) {}

    public function __invoke(Request $request): JsonResponse
    {
        $content = $request->getContent();
        $body = strlen($content) <= 1024 ? json_decode($content, true) : null;
        if (! is_array($body) || array_is_list($body) || count($body) !== 2 || array_diff(array_keys($body), ['table', 'count']) !== []) {
            throw RestException::invalidBody('Expected {"table": ..., "count": ...}.');
        }
        $table = $body['table'] ?? null;
        $count = $body['count'] ?? null;
        if (! is_string($table) || preg_match(self::NAME, $table) !== 1) {
            throw RestException::invalidBody('table is not a table name.');
        }
        if (! is_int($count)) {
            throw RestException::invalidBody('count must be an integer.');
        }

        return new JsonResponse([...$this->reservations->reserve($request, $table, $count), 'server_time' => now()->toIso8601String()], 200, ['Cache-Control' => 'no-store, private']);
    }
}
