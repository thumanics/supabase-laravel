<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Http\Requests\Studio\PlatformSettingsRequest;
use App\Services\Studio\PlatformSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Studio > Configuration: the platform settings an administrator changes
 * instead of the .env (see PlatformSettings).
 *
 * - GET  /api/studio/platform-settings               groups, items, env-only list
 * - PUT  /api/studio/platform-settings               partial update (settings, reset, clear)
 * - POST /api/studio/platform-settings/metrics-token new Prometheus token, returned once
 *
 * Administrators only (route group); writes need a recent authentication.
 * No answer carries a secret: only `configured`, but the new metrics token,
 * once, in the response of its rotation.
 */
class PlatformSettingsController extends Controller
{
    public function index(PlatformSettings $settings): JsonResponse
    {
        return $this->answer($settings);
    }

    public function update(PlatformSettingsRequest $request, PlatformSettings $settings): JsonResponse
    {
        /** @var array{settings?: array<string, mixed>, reset?: list<string>, clear?: list<string>} $data */
        $data = $request->validated();

        $userId = $request->user()?->getAuthIdentifier();
        $result = $settings->update($data['settings'] ?? [], $data['reset'] ?? [], $data['clear'] ?? [], is_numeric($userId) ? (int) $userId : null);

        activity('studio')
            ->causedBy($request->user())
            ->event('platform_settings.updated')
            ->withProperties(['keys' => $result['changed'], 'reset' => $result['reset'], 'cleared' => $result['cleared'], 'ip' => $request->ip()])
            ->log('studio platform settings');

        return $this->answer($settings);
    }

    public function rotateMetricsToken(Request $request, PlatformSettings $settings): JsonResponse
    {
        $userId = $request->user()?->getAuthIdentifier();
        $token = $settings->rotateMetricsToken(is_numeric($userId) ? (int) $userId : null);

        activity('studio')
            ->causedBy($request->user())
            ->event('platform_settings.metrics_token_rotated')
            ->withProperties(['keys' => [PlatformSettings::METRICS_TOKEN], 'ip' => $request->ip()])
            ->log('studio platform settings');

        return (new JsonResponse(['data' => ['token' => $token]]))->header('Cache-Control', 'no-store');
    }

    private function answer(PlatformSettings $settings): JsonResponse
    {
        return (new JsonResponse(['data' => [
            'groups' => $settings->describe(),
            'env_only' => $settings->envOnly(),
        ]]))->header('Cache-Control', 'no-store');
    }
}
