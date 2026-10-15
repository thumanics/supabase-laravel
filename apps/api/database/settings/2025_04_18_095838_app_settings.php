<?php

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    public function up(): void
    {
        $this->migrator->inGroup('general', function ($blueprint) {
            $blueprint->add('site_name', config('app.appname'));
            $blueprint->add('site_description', "Demandez la création d'un compte pour accéder à votre espace.");
            $blueprint->add('site_information', config('app.appname')." est une plateforme concue pour le scraping de données à partir de sites web. Elle offre une interface conviviale pour extraire facilement configurer des tâches de scraping pour collecter des données à des fins d'analyse, de recherche ou d'automatisation.");
            $blueprint->add('site_logo');
            $blueprint->add('site_subtitle', config('app.appname'));
            $blueprint->add('site_active', true);
            $blueprint->add('site_web', 'resurex.com');
            $blueprint->add('accept_terms', "AI-Scrapping est une plateforme concue pour le scraping de données à partir de sites web. Elle offre une interface conviviale pour extraire facilement configurer des tâches de scraping pour collecter des données à des fins d'analyse, de recherche ou d'automatisation.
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
