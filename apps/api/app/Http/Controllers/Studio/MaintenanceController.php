<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\MaintenanceRequest;
use App\Services\Studio\MaintenanceMode;
use Illuminate\Http\JsonResponse;

/**
 * Studio > Modules de la plateforme > Maintenance (see MaintenanceMode).
 *
 * - GET /api/studio/maintenance   the stored state and what is in force
 * - PUT /api/studio/maintenance   the whole state: `enabled`, `message` or
 *   `messages` {fr,en,pt}, `until` (planned end), `scheduled_at` (announced start)
 *
 * Administrators only (route group); the write needs a recent authentication
 * and is recorded in the `studio` activity log.
 */
class MaintenanceController extends Controller
{
    public function show(MaintenanceMode $maintenance): JsonResponse
    {
        return $this->answer($maintenance);
    }

    public function update(MaintenanceRequest $request, MaintenanceMode $maintenance): JsonResponse
    {
        /** @var array{enabled: bool, message?: ?string, messages?: array<string, ?string>, until?: ?string, scheduled_at?: ?string} $data */
        $data = $request->validated();
        $userId = $request->user()?->getAuthIdentifier();

        $maintenance->update($data, is_numeric($userId) ? (int) $userId : null);

        $state = $maintenance->describe();

        activity('studio')
            ->causedBy($request->user())
            ->event('maintenance.updated')
            ->withProperties([
                'enabled' => $state['enabled'],
                'active' => $state['active'],
                'until' => $state['until'],
                'scheduled_at' => $state['scheduled_at'],
                'ip' => $request->ip(),
            ])
            ->log('studio maintenance');

        return $this->answer($maintenance);
    }

    private function answer(MaintenanceMode $maintenance): JsonResponse
    {
        return (new JsonResponse(['data' => $maintenance->describe()]))->header('Cache-Control', 'no-store');
    }
}
