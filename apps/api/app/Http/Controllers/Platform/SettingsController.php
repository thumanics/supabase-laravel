<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Http\Middleware\AuthenticatePlatform;
use App\Models\Platform\PlatformProject;
use App\Platform\PlatformLimits;
use App\Services\Studio\PlatformFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Settings of the installation (registry): the default limits of every
 * project and the domain new projects are named under. The settings of a
 * project stay in its own database, out of reach of this API.
 */
class SettingsController extends PlatformController
{
    public function show(PlatformLimits $limits): JsonResponse
    {
        return response()->json(['data' => $this->present($limits)]);
    }

    public function update(Request $request, PlatformLimits $limits): JsonResponse
    {
        $input = $request->json()->all();
        $actor = AuthenticatePlatform::actor($request);

        if (array_key_exists('default_limits', $input)) {
            if (! is_array($input['default_limits'])) {
                return $this->error(422, 'validation_failed', 'default_limits must be an object.');
            }

            try {
                $clean = $limits->validate($input['default_limits']);
            } catch (InvalidArgumentException $e) {
                return $this->error(422, 'validation_failed', $e->getMessage());
            }

            $before = $limits->defaults()['max_users'];
            $limits->put(PlatformLimits::DEFAULT_LIMITS, $clean + array_fill_keys(PlatformLimits::KEYS, null), $actor);
            $usersChanged = $limits->defaults()['max_users'] !== $before;
        }

        if (array_key_exists('base_domain', $input)) {
            $domain = $input['base_domain'];

            if ($domain !== null && (! is_string($domain) || preg_match(DomainsController::HOST_PATTERN, $domain) !== 1)) {
                return $this->error(422, 'validation_failed', 'base_domain must be a lowercase domain name or null.');
            }

            $limits->put(PlatformLimits::BASE_DOMAIN, $domain, $actor);
        }

        // The limits travel with the cached host -> project resolutions.
        foreach (PlatformProject::query()->with(['domains', 'origins'])->get() as $project) {
            $this->registry->forget($this->registry->toProject($project));

            if ($usersChanged ?? false) {
                $this->syncUserGuard($project);
            }
        }

        return response()->json(['data' => $this->present($limits)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(PlatformLimits $limits): array
    {
        $domain = $limits->setting(PlatformLimits::BASE_DOMAIN);

        return [
            'default_limits' => $limits->defaults(),
            'base_domain' => is_string($domain) ? $domain : null,
            'features' => array_keys(PlatformFeatures::catalogue()),
        ];
    }
}
