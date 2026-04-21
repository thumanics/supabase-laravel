<?php

namespace Database\Seeders;

use App\Models\Menu;
use Illuminate\Database\Seeder;

class MenuDescriptionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     * Updates existing menus with multilingual descriptions
     */
    public function run(): void
    {
        $descriptions = [
            'home' => [
                'fr' => "Page d'accueil du tableau de bord avec un aperçu des statistiques clés et des informations importantes.",
                'en' => "Dashboard homepage with an overview of key statistics and important information.",
                'pt' => "Página inicial do painel com uma visão geral das principais estatísticas e informações importantes.",
            ],
            'analytics' => [
                'fr' => "Consultez les analyses et statistiques détaillées de l'application.",
                'en' => "View detailed application analytics and statistics.",
                'pt' => "Veja as análises e estatísticas detalhadas da aplicação.",
            ],
            'notifications' => [
                'fr' => "L'historique des notifications qui vous ont été adressées, dans le cadre des affaires en cours de clôtures, est disponible via ce lien.",
                'en' => "The history of notifications addressed to you, concerning pending or closed cases, is available via this link.",
                'pt' => "O histórico de notificações que lhe foram enviadas, no âmbito de processos em curso ou encerrados, está disponível através deste link.",
            ],
            'aiscrapping' => [
                'fr' => "Scrapping des sites web, extraction des données et analyse des informations.",
                'en' => "Scrapping of websites, data extraction and information analysis.",
                'pt' => "Scrapping de sites web, extração de dados e análise de informações.",
            ],
            'documents' => [
                'fr' => "Les dépôts que vous avez effectués, dans le cadre des affaires non clôturées, sont disponibles ici.",
                'en' => "The filings you have made, concerning open cases, are available here.",
                'pt' => "Os depósitos que efetuou, no âmbito de processos não encerrados, estão disponíveis aqui.",
            ],
            'settings' => [
                'fr' => "Gérez les paramètres de votre compte, vos préférences et les configurations de l'application.",
                'en' => "Manage your account settings, preferences, and application configurations.",
                'pt' => "Gira as configurações da sua conta, preferências e configurações da aplicação.",
            ],
            'logs' => [
                'fr' => "Consultez l'historique complet des activités et actions effectuées sur la plateforme pour un suivi détaillé.",
                'en' => "Consult the complete history of activities and actions performed on the platform for detailed monitoring.",
                'pt' => "Consulte o histórico completo de atividades e ações realizadas na plataforma para um acompanhamento detalhado.",
            ],
            'users' => [
                'fr' => "Gérez les utilisateurs de la plateforme : création, modification, suppression et attribution des rôles.",
                'en' => "Manage platform users: creation, modification, deletion, and role assignment.",
                'pt' => "Gira os utilizadores da plataforma: criação, modificação, exclusão e atribuição de funções.",
            ],
            'managemenu' => [
                'fr' => "Configurez et organisez les menus de navigation de l'application selon vos besoins.",
                'en' => "Configure and organize the application's navigation menus according to your needs.",
                'pt' => "Configure e organize os menus de navegação da aplicação de acordo com as suas necessidades.",
            ],
            'categories' => [
                'fr' => "Créez et gérez les catégories pour organiser et classifier les différents éléments de la plateforme.",
                'en' => "Create and manage categories to organize and classify the different elements of the platform.",
                'pt' => "Crie e gira categorias para organizar e classificar os diferentes elementos da plataforma.",
            ],
            'roles' => [
                'fr' => "Définissez et gérez les rôles utilisateurs avec leurs permissions spécifiques pour contrôler les accès.",
                'en' => "Define and manage user roles with specific permissions to control access.",
                'pt' => "Defina e gira as funções dos utilizadores com as suas permissões específicas para controlar o acesso.",
            ],
            'permissions' => [
                'fr' => "Configurez les permissions et droits d'accès pour chaque fonctionnalité de l'application.",
                'en' => "Configure permissions and access rights for each application functionality.",
                'pt' => "Configure as permissões e direitos de acesso para cada funcionalidade da aplicação.",
            ],
        ];

        foreach ($descriptions as $menuName => $description) {
            Menu::where('name', $menuName)->update([
                'description' => $description
            ]);
        }

        $this->command->info('Menu descriptions updated successfully for ' . count($descriptions) . ' menus.');
    }
}
