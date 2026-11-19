<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Services\Studio\Reports\PrometheusExporter;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET /api/metrics: the current figures in the Prometheus text format, for
 * the supervision stack. Not behind a session: a bearer token
 * (STUDIO_METRICS_TOKEN, compared with hash_equals) is the only way in, and
 * the endpoint does not exist (404) while no token is configured.
 */
class MetricsController extends Controller
{
    public function __invoke(Request $request, PrometheusExporter $exporter): Response
    {
        $token = (string) config('studio.reports.token', '');
        abort_if($token === '', 404);

        $given = (string) $request->bearerToken();
        if ($given === '' || ! hash_equals($token, $given)) {
            return new Response('Unauthorized', 401, ['WWW-Authenticate' => 'Bearer', 'Content-Type' => 'text/plain; charset=utf-8']);
        }

        return new Response($exporter->render(), 200, ['Content-Type' => PrometheusExporter::CONTENT_TYPE]);
    }
}
