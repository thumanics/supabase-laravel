<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Actions\Dashboard\BuildStudioDashboard;
use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\ShowStudioDashboardRequest;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/studio/dashboard?period=24h|7d|30d: the blocks of the home page of
 * an administrator (alerts, traffic, payments, accounting, SMS, backups,
 * advisor, database, offline sync, maintenance, extra services), computed
 * independently and cached 60 s. Administrators only (route group
 * `role:admin` + request).
 */
class DashboardController extends Controller
{
    public function __invoke(ShowStudioDashboardRequest $request, BuildStudioDashboard $dashboard): JsonResponse
    {
        return new JsonResponse(['data' => $dashboard->handle($request->period())]);
    }
}
