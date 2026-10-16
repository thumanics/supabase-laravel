<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * Replaces the AI-Scrapping wording inherited from the template the project
 * was cloned from.
 *
 * The creating migration now writes the new wording on a fresh install; this
 * one carries it to databases that already ran it. A value is only replaced
 * while it still describes the scraping platform, so a text an administrator
 * rewrote from the settings screen is left alone.
 */
return new class extends SettingsMigration
{
    public function up(): void
    {
        $appName = config('app.appname');

        $this->replaceScrapingText(
            'general.site_information',
            $appName.' est un socle applicatif inspiré de Supabase, écrit en Laravel et Angular : authentification et sessions sécurisées, API de données, stockage de fichiers et temps réel, sur lesquels bâtir vos modules.',
        );

        $this->replaceScrapingText(
            'general.accept_terms',
            $appName.' est un socle applicatif inspiré de Supabase, écrit en Laravel et Angular.
             En utilisant ce site, vous acceptez les termes et conditions de notre politique de confidentialité. Veuillez lire attentivement ces termes avant d\'utiliser notre plateforme. Si vous n\'acceptez pas ces termes, veuillez ne pas utiliser notre site.',
        );
    }

    /**
     * Deliberately irreversible: the scraping wording is not worth restoring.
     */
    public function down(): void
    {
        // Nothing to undo.
    }

    private function replaceScrapingText(string $property, string $text): void
    {
        $this->migrator->update(
            $property,
            fn (?string $current): ?string => $current !== null && str_contains(mb_strtolower($current), 'scraping') ? $text : $current,
        );
    }
};
