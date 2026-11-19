<?php

declare(strict_types=1);

namespace App\Http\Controllers\Studio;

use App\Http\Controllers\Controller;
use App\Services\Studio\FeatureConflict;
use App\Services\Studio\PlatformFeatures;
use App\Services\Studio\RoleFeaturePreview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Studio > Modules de la plateforme: the bricks of the platform an
 * administrator turns on or off (see PlatformFeatures).
 *
 * - GET /api/studio/features         every brick, its state, its dependencies
 * - PUT /api/studio/features/{key}   `state` (all|admins|off; the legacy `enabled` bool
 *                                    still works), `cascade` (bool, default false)
 * - GET /api/studio/features/preview `role`: what that role reaches and sees (read only)
 *
 * Administrators only (route group); writes need a recent authentication.
 * A brick is never more open than the bricks it needs: lowering one that others
 * need, or opening one whose requirements are lower, is a 422 listing those
 * bricks; `cascade` moves them too. An admin screen (admin_only) takes `admins`
 * and `off` only (`all` means `admins`).
 * The authentication switches (SMS, passkeys, SSO) and the core bricks are
 * not switchable here (422). Data is never deleted.
 */
class PlatformFeaturesController extends Controller
{
    public function index(PlatformFeatures $features): JsonResponse
    {
        return $this->answer($features);
    }

    /**
     * What a role gets: bricks reached, sidebar (same path as /api/user-menus),
     * what is hidden and why. Without `role`: `user` when it exists.
     */
    public function preview(Request $request, RoleFeaturePreview $preview): JsonResponse
    {
        $roles = $preview->roles();

        $data = $request->validate([
            'role' => ['sometimes', 'string', Rule::in($roles)],
        ]);

        $role = $data['role'] ?? (in_array('user', $roles, true) ? 'user' : ($roles[0] ?? 'user'));

        return (new JsonResponse(['data' => $preview->for($role, $request)]))->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, PlatformFeatures $features, string $feature): JsonResponse
    {
        $data = $request->validate([
            'state' => ['required_without:enabled', Rule::in(PlatformFeatures::STATES)],
            'enabled' => ['required_without:state', 'boolean'],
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
            $changes = $features->switch(
                $feature,
                (string) ($data['state'] ?? PlatformFeatures::fromBoolean($feature, (bool) $data['enabled'])),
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
            ->withProperties([
                'feature' => $feature,
                'old_state' => $changes[$feature]['from'] ?? $features->state($feature),
                'new_state' => $features->state($feature),
                'enabled' => $features->enabled($feature),
                'changed' => array_keys($changes),
                'changes' => $changes,
                'ip' => $request->ip(),
            ])
            ->log('studio platform features');

        return $this->answer($features, array_keys($changes));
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
