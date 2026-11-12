<?php

namespace App\Settings;

use App\Models\AppSettingsMedia;
use Spatie\LaravelSettings\Settings;

class AppSettings extends Settings
{
    public string $site_name;

    public ?string $site_description;

    public ?string $site_information;

    public ?string $site_logo;

    public ?string $site_subtitle;

    public bool $site_active = true;

    public string $site_web;

    public ?string $accept_terms;

    /** Vex colour theme of the web application (see THEMES). */
    public string $site_theme = 'apple';

    /** @var list<string> the themes declared in apps/web/tailwind.config.ts */
    public const THEMES = ['apple', 'default', 'teal', 'green', 'purple', 'red', 'orange'];

    public static function group(): string
    {
        return 'general';
    }

    public function getLogoUrl(): ?string
    {
        $media = AppSettingsMedia::getMediaForSetting('site_logo');

        return $media?->getUrl();
    }
}
