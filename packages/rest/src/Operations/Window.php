<?php

namespace SupabaseLaravel\Rest\Operations;

use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Query\RestQuery;

/**
 * Which slice of rows to return: `limit`/`offset` parameters or the
 * `Range: 0-9` header, capped by the controller's Orion maxLimit() and
 * `rest.max_rows` (like PostgREST's db-max-rows: silently).
 */
final class Window
{
    public function __construct(
        public readonly int $offset,
        public readonly ?int $limit,
    ) {}

    public static function resolve(Request $request, RestQuery $query, ?int ...$caps): self
    {
        $offset = $query->offset;
        $limit = $query->limit;

        $range = $request->headers->get('Range');
        if ($range !== null && $range !== '') {
            if (! preg_match('/^(?:items=)?(\d+)-(\d*)$/', trim($range), $match)) {
                throw new RestException(416, 'PGRST103', 'Requested range not satisfiable', "Invalid Range header: {$range}");
            }
            $offset ??= (int) $match[1];
            if ($match[2] !== '' && $limit === null) {
                $limit = max(0, (int) $match[2] - (int) $match[1] + 1);
            }
        }

        $caps = array_filter($caps, fn (?int $cap): bool => $cap !== null && $cap > 0);
        if ($caps !== []) {
            $cap = min($caps);
            $limit = $limit === null ? $cap : min($limit, $cap);
        }

        return new self($offset ?? 0, $limit);
    }
}
