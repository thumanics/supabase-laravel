<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Actions\Dashboard\BuildDashboard;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ShowDashboardRequest;
use App\Http\Resources\DashboardResource;

/**
 * GET /api/admin/dashboard: key figures, sign-ins per day, state of the
 * services and latest activity, administrators only (route group
 * `role:admin` + ShowDashboardRequest).
 */
class DashboardController extends Controller
{
    public function __invoke(ShowDashboardRequest $request, BuildDashboard $dashboard): DashboardResource
    {
        return new DashboardResource($dashboard->handle($request->days()));
    }
}
