<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Studio\Reports\MetricsRecorder;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Counts the requests of the `api` group per route and status class for
 * Studio > Reports. The start is noted before the request, the counters are
 * incremented in terminate() (after the response left): the cost on the
 * request path is one clock read. Whatever goes wrong here is ignored.
 */
class RecordApiMetrics
{
    private const STARTED = 'studio_metrics_started';

    public function __construct(private readonly MetricsRecorder $recorder) {}

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(self::STARTED, microtime(true));

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        try {
            $started = $request->attributes->get(self::STARTED);
            if (! is_float($started)) {
                return;
            }

            $this->recorder->recordRequest($request, $response->getStatusCode(), (microtime(true) - $started) * 1000);
        } catch (Throwable) {
            // Metrics never fail a request.
        }
    }
}
