<?php

declare(strict_types=1);

namespace SupabaseLaravel\Sync\Support;

use Illuminate\Http\Request;

/**
 * The caller's request as the request of another method of the Data API
 * (`PATCH`, `POST`, `DELETE` of /rest/v1/{table}), with nothing of the sync
 * endpoint's own body, query string or range: what the table pipeline, the
 * table's middleware and the Orion actions are given.
 */
final class PipelineRequest
{
    public static function as(Request $base, string $method): Request
    {
        $request = $base->duplicate([], []);
        $request->setMethod($method);
        $request->server->set('REQUEST_METHOD', $method);
        $request->server->set('QUERY_STRING', '');
        $request->setJson($request->request);

        $request->headers->remove('Range');
        $request->headers->set('Prefer', 'return=representation');

        return $request;
    }
}
