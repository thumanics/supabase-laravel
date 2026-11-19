<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Services\Studio\Reports\DatabaseReport;
use App\Services\Studio\Reports\JobsReport;
use App\Services\Studio\Reports\TrafficReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * Studio > Reports: the health of the installation in one answer.
 *
 * - GET /api/studio/reports?period=1h|24h|7d   API traffic (from the
 *   buckets the middleware RecordApiMetrics fills), database, jobs,
 *   realtime and storage
 *
 * Administrators only (route group). The blocks are independent: one that
 * cannot be read says so (`available: false` and a short reason) and the
 * others are still answered.
 */
class ReportsController extends Controller
{
    public function show(Request $request, TrafficReport $traffic, DatabaseReport $database, JobsReport $jobs): JsonResponse
    {
        $data = $request->validate([
            'period' => ['sometimes', 'nullable', 'string', 'in:'.implode(',', array_keys(TrafficReport::PERIODS))],
        ]);
        $period = (string) (($data['period'] ?? null) ?: '24h');

        $since = now()->utc()->subSeconds(TrafficReport::PERIODS[$period][0] * TrafficReport::PERIODS[$period][1]);

        try {
            $trafficBlock = ['available' => true, 'reason' => null] + $traffic->report($period);
        } catch (Throwable) {
            $trafficBlock = ['available' => false, 'reason' => 'error', 'enabled' => (bool) config('studio.reports.enabled', true)];
        }

        return new JsonResponse(['data' => [
            'period' => $period,
            'generated_at' => now()->toIso8601String(),
            'traffic' => $trafficBlock,
            'database' => $database->report(),
            'jobs' => $jobs->report($since),
        ]]);
    }
}
