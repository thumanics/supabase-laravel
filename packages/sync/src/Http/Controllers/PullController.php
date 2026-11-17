<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Sync\Pull\PullService;

/**
 * `GET /sync/v1/pull?tables=a,b&cursor=…&limit=…`. See PullService for what
 * comes back.
 */
class PullController
{
    public function __construct(private readonly PullService $pull) {}

    public function __invoke(Request $request): JsonResponse
    {
        // Before anything reads where this request's reads go: the pull reads
        // on the primary, never on the replica (a journal cursor that moved
        // on must not be answered from a database that lags behind).
        $request->headers->set('Prefer', 'read=primary');

        $tables = $this->tables($request);
        $cursor = $request->query('cursor');
        if ($cursor !== null && (! is_string($cursor) || $cursor === '' || strlen($cursor) > 2048)) {
            throw RestException::parse('The cursor is not valid.', 'Start again without a cursor.');
        }

        $limit = $request->query('limit');
        if ($limit !== null && (! is_string($limit) || preg_match('/^\d{1,6}$/', $limit) !== 1)) {
            throw RestException::parse('The limit must be a positive integer.');
        }

        $body = $this->pull->pull($request, $tables, $cursor, $this->pull->pageSize($limit === null ? null : (int) $limit));

        return new JsonResponse($body, 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * @return list<string>
     */
    private function tables(Request $request): array
    {
        $value = $request->query('tables');
        if (! is_string($value) || $value === '') {
            throw RestException::parse('The `tables` parameter is required.', 'tables=categories,countries');
        }

        $tables = array_values(array_unique(explode(',', $value)));
        $max = max(1, (int) config('sync.max_tables', 10));

        if (count($tables) > $max) {
            throw RestException::parse("At most {$max} tables per request.");
        }

        foreach ($tables as $table) {
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,62}$/', $table) !== 1) {
                throw RestException::parse('The table name is not valid.', $table);
            }
        }

        return $tables;
    }
}
