<?php

namespace App\Http\Resources;

use App\Services\Studio\MaintenanceMode;
use App\Services\Studio\PlatformFeatures;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;
use SupabaseLaravel\Auth\Services\Captcha\CaptchaManager;
use SupabaseLaravel\Auth\Settings\AuthSettings;

class AppSettingsResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $disk = 'apps';

        return [
            'site_name' => $this->site_name,
            'site_description' => __('app_settings.site_description'),
            'site_informations' => __('app_settings.site_information'),
            'site_subtitle' => $this->site_subtitle,
            'site_logo' => $this->site_logo ? asset(Storage::disk($disk)->url($this->site_logo)) : null,
            'site_active' => $this->site_active,
            'site_web' => $this->site_web,
            'accept_terms' => $this->accept_terms,
            // Public: the theme is applied before sign-in (guest pages included).
            'site_theme' => $this->site_theme,
            // Public on purpose: the guest pages hide "Create an account" when an
            // administrator closed the sign-ups (POST /api/register then answers 403).
            'signup_enabled' => app(AuthSettings::class)->signupEnabled(),
            // Public too: the login page only offers the methods that are on.
            'sign_in_methods' => app(AuthSettings::class)->signInMethods(),
            // Public too: the guest forms render the CAPTCHA of the provider chosen
            // in the studio. The site key is public by design; the secret never leaves the server.
            'captcha' => app(CaptchaManager::class)->publicConfig(),
            // Public too: the bricks that are on, so that the front hides the links
            // and guards the routes of those that are off (an off brick answers 404).
            'features' => app(PlatformFeatures::class)->enabledKeys(),
            // Public too: the maintenance (on, or announced), so that the front
            // shows its page or its banner. Nothing but `active: false` otherwise.
            'maintenance' => app(MaintenanceMode::class)->publicState(app()->getLocale()),
            'translations' => [
                'site_description' => [
                    'fr' => __('app_settings.site_description', [], 'fr'),
                    'pt' => __('app_settings.site_description', [], 'pt'),
                    'en' => __('app_settings.site_description', [], 'en'),
                ],
                'site_information' => [
                    'fr' => __('app_settings.site_information', [], 'fr'),
                    'pt' => __('app_settings.site_information', [], 'pt'),
                    'en' => __('app_settings.site_information', [], 'en'),
                ],
            ],
        ];
    }
}
