<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Services\Studio\FeatureConflict;
use App\Services\Studio\PlatformFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Studio > Modules de la plateforme: the bricks of the platform an
 * administrator turns on or off (see PlatformFeatures).
 *
 * - GET /api/studio/features         every brick, its state, its dependencies
 * - PUT /api/studio/features/{key}   `enabled` (bool), `cascade` (bool, default false)
 *
 * Administrators only (route group); writes need a recent authentication.
 * Turning a brick off while another one that is on needs it, or on while one
 * it needs is off, is a 422 listing those bricks; `cascade` switches them too.
 * The authentication switches (SMS, passkeys, SSO) and the core bricks are
 * not switchable here (422). Data is never deleted.
 */
class PlatformFeaturesController extends Controller
{
    public function index(PlatformFeatures $features): JsonResponse
    {
        return $this->answer($features);
    }

    public function update(Request $request, PlatformFeatures $features, string $feature): JsonResponse
    {
        $data = $request->validate([
            'enabled' => ['required', 'boolean'],
            'cascade' => ['sometimes', 'boolean'],
        ]);

        if (! PlatformFeatures::exists($feature)) {
            if (array_key_exists($feature, PlatformFeatures::authSwitches()) || in_array($feature, PlatformFeatures::core(), true)) {
                return new JsonResponse([
                    'message' => __('studio.feature_not_switchable'),
                    'code' => 'feature_not_switchable',
                ], 422);
            }

            abort(404);
        }

        $userId = $request->user()?->getAuthIdentifier();

        try {
            $changed = $features->switch(
                $feature,
                (bool) $data['enabled'],
                (bool) ($data['cascade'] ?? false),
                is_numeric($userId) ? (int) $userId : null,
            );
        } catch (FeatureConflict $e) {
            return new JsonResponse([
                'message' => __('studio.'.$e->reason, ['features' => implode(', ', $e->related)]),
                'code' => $e->reason,
                'features' => $e->related,
            ], 422);
        }

        activity('studio')
            ->causedBy($request->user())
            ->event('platform_features.updated')
            ->withProperties(['feature' => $feature, 'enabled' => (bool) $data['enabled'], 'changed' => $changed, 'ip' => $request->ip()])
            ->log('studio platform features');

        return $this->answer($features, $changed);
    }

    /**
     * @param  list<string>  $changed
     */
    private function answer(PlatformFeatures $features, array $changed = []): JsonResponse
    {
        return (new JsonResponse(['data' => [
            'features' => $features->describe(),
            'changed' => $changed,
        ]]))->header('Cache-Control', 'no-store');
    }
}
