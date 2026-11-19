<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Laravel\Socialite\Facades\Socialite;
use SupabaseLaravel\Auth\Services\Captcha\CaptchaManager;
use SupabaseLaravel\Auth\Settings\AuthSettings;

/**
 * The auth settings for the administration: the effective values under
 * `data`, what the screen needs to explain them under `meta` (defaults of
 * the config, keys overridden in the database, providers that can be
 * enabled).
 *
 * @property-read AuthSettings $resource
 */
class AuthSettingsResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return $this->resource->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function with(Request $request): array
    {
        return [
            'meta' => [
                'defaults' => $this->resource->defaults(),
                'overridden' => array_keys($this->resource->overrides()),
                'available_providers' => $this->resource->availableProviders(),
                // Every supported provider, configured or not (no credential).
                'providers' => $this->resource->providers(),
                // Without laravel/socialite the OAuth routes answer 404.
                'socialite_installed' => class_exists(Socialite::class),
                // Which CAPTCHA providers the server can use; never a key or a secret.
                'captcha' => [
                    'providers' => array_map(
                        static fn (string $provider): array => ['name' => $provider, 'configured' => app(CaptchaManager::class)->configured($provider)],
                        CaptchaManager::PROVIDERS,
                    ),
                    'env' => ['CAPTCHA_SITE_KEY', 'CAPTCHA_SECRET'],
                ],
            ],
        ];
    }
}
