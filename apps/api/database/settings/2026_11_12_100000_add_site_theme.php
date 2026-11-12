<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * The colour theme of the web application, chosen on the settings screen
 * and applied to every visitor (one of App\Settings\AppSettings::THEMES).
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->add('general.site_theme', 'apple');
    }

    public function down(): void
    {
        $this->migrator->delete('general.site_theme');
    }
};
