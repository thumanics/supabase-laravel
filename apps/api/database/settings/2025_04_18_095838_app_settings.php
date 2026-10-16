<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->inGroup('general', function ($blueprint) {
            $blueprint->add('site_name', config('app.appname'));
            $blueprint->add('site_description', "Demandez la création d'un compte pour accéder à votre espace.");
            $blueprint->add('site_information', config('app.appname').' est un socle applicatif inspiré de Supabase, écrit en Laravel et Angular : authentification et sessions sécurisées, API de données, stockage de fichiers et temps réel, sur lesquels bâtir vos modules.');
            $blueprint->add('site_logo');
            $blueprint->add('site_subtitle', config('app.appname'));
            $blueprint->add('site_active', true);
            $blueprint->add('site_web', 'resurex.com');
            $blueprint->add('accept_terms', config('app.appname')." est un socle applicatif inspiré de Supabase, écrit en Laravel et Angular.
             En utilisant ce site, vous acceptez les termes et conditions de notre politique de confidentialité. Veuillez lire attentivement ces termes avant d'utiliser notre plateforme. Si vous n'acceptez pas ces termes, veuillez ne pas utiliser notre site.");
        });
    }

    // Optionnel : méthode down si vous souhaitez pouvoir annuler la migration
    public function down(): void
    {
        $this->migrator->inGroup('general', function ($blueprint) {
            $blueprint->delete('site_name');
            $blueprint->delete('site_description');
            $blueprint->delete('site_information');
            $blueprint->delete('site_logo');
            $blueprint->delete('site_subtitle');
            $blueprint->delete('site_active');
            $blueprint->delete('site_web');
            $blueprint->delete('accept_terms');
        });
    }
};
