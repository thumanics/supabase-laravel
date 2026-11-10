<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Menu;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * The built-in sidebar entries.
 *
 * Re-seeding upserts them by `slug` instead of truncating the table: the
 * `menus` table also holds the entries ModuleMenuSynchronizer writes for the
 * runtime modules, and those must survive a re-seed. A built-in entry gets its
 * seeded values back; every other row is left untouched.
 */
class MenuSeeder extends Seeder
{
    public function run(): void
    {
        // Récupérer les IDs des catégories
        $dashboardCategory = Category::where('name', 'Dashboard')->first();
        $administrationCategory = Category::where('name', 'Administration')->first();
        $autorisationCategory = Category::where('name', 'Autorisation')->first();

        $menus = [
            // Dashboard Category
            ['name' => 'home', 'description' => json_encode(['fr' => "Page d'accueil du tableau de bord avec un aperçu des statistiques clés et des informations importantes.", 'en' => 'Dashboard homepage with an overview of key statistics and important information.', 'pt' => 'Página inicial do painel com uma visão geral das principais estatísticas e informações importantes.']), 'icon' => 'home', 'color' => '#dc2626', 'route' => '/index', 'roles' => json_encode(['user', 'admin']), 'slug' => Str::slug('home'), 'category_id' => $dashboardCategory->id, 'order' => 1, 'disable' => true],
            ['name' => 'analytics', 'description' => json_encode(['fr' => "Consultez les analyses et statistiques détaillées de l'application.", 'en' => 'View detailed application analytics and statistics.', 'pt' => 'Veja as análises e estatísticas detalhadas da aplicação.']), 'icon' => 'book', 'color' => '#2563eb', 'route' => '/index/dashboard', 'roles' => json_encode(['admin']), 'slug' => Str::slug('analytics'), 'category_id' => $dashboardCategory->id, 'order' => 2, 'disable' => true],
            ['name' => 'notifications', 'description' => json_encode(['fr' => "L'historique des notifications qui vous ont été adressées est disponible via ce lien.", 'en' => 'The history of the notifications addressed to you is available via this link.', 'pt' => 'O histórico das notificações que lhe foram enviadas está disponível através deste link.']), 'slug' => Str::slug('notifications'), 'icon' => 'event', 'color' => '#16a34a', 'route' => '/index/notifications/all', 'roles' => json_encode(['user', 'admin']), 'category_id' => $dashboardCategory->id, 'order' => 3, 'disable' => true],

            ['name' => 'settings', 'description' => json_encode(['fr' => "Gérez les paramètres de votre compte, vos préférences et les configurations de l'application.", 'en' => 'Manage your account settings, preferences, and application configurations.', 'pt' => 'Gira as configurações da sua conta, preferências e configurações da aplicação.']), 'icon' => 'settings', 'color' => '#4b5563', 'route' => '/index/settings', 'roles' => json_encode(['user', 'admin']), 'slug' => Str::slug('settings'), 'category_id' => $dashboardCategory->id, 'order' => 9, 'disable' => true],

            // Administration Category
            ['name' => 'logs', 'description' => json_encode(['fr' => "Consultez l'historique complet des activités et actions effectuées sur la plateforme pour un suivi détaillé.", 'en' => 'Consult the complete history of activities and actions performed on the platform for detailed monitoring.', 'pt' => 'Consulte o histórico completo de atividades e ações realizadas na plataforma para um acompanhamento detalhado.']), 'icon' => 'bar_chart', 'color' => '#9333ea', 'route' => '/index/log', 'roles' => json_encode(['admin']), 'slug' => Str::slug('logs'), 'category_id' => $administrationCategory->id, 'order' => 10, 'disable' => true],
            ['name' => 'users', 'description' => json_encode(['fr' => 'Gérez les utilisateurs de la plateforme : création, modification, suppression et attribution des rôles.', 'en' => 'Manage platform users: creation, modification, deletion, and role assignment.', 'pt' => 'Gira os utilizadores da plataforma: criação, modificação, exclusão e atribuição de funções.']), 'icon' => 'person', 'color' => '#0d9488', 'route' => '/index/users', 'roles' => json_encode(['admin']), 'slug' => Str::slug('users'), 'category_id' => $administrationCategory->id, 'order' => 11, 'disable' => true],
            ['name' => 'managemenu', 'description' => json_encode(['fr' => "Configurez et organisez les menus de navigation de l'application selon vos besoins.", 'en' => "Configure and organize the application's navigation menus according to your needs.", 'pt' => 'Configure e organize os menus de navegação da aplicação de acordo com as suas necessidades.']), 'icon' => 'menu', 'color' => '#0891b2', 'route' => '/index/managemenu', 'roles' => json_encode(['admin']), 'slug' => Str::slug('managemenu'), 'category_id' => $administrationCategory->id, 'order' => 12, 'disable' => true],
            ['name' => 'categories', 'description' => json_encode(['fr' => 'Créez et gérez les catégories pour organiser et classifier les différents éléments de la plateforme.', 'en' => 'Create and manage categories to organize and classify the different elements of the platform.', 'pt' => 'Crie e gira categorias para organizar e classificar os diferentes elementos da plataforma.']), 'icon' => 'category', 'color' => '#f59e0b', 'route' => '/index/category', 'roles' => json_encode(['admin']), 'slug' => Str::slug('categories'), 'category_id' => $administrationCategory->id, 'order' => 13, 'disable' => true],
            // Studio (phase 9): the generic table editor over /rest/v1.
            ['name' => 'studio-tables', 'description' => json_encode(['fr' => "Parcourez et modifiez les tables exposées par l'API de données, sous vos propres politiques RLS.", 'en' => 'Browse and edit the tables exposed by the Data API, under your own RLS policies.', 'pt' => 'Explore e edite as tabelas expostas pela API de dados, sob as suas próprias políticas RLS.']), 'icon' => 'table_chart', 'color' => '#0891b2', 'route' => '/index/studio/tables', 'roles' => json_encode(['admin']), 'slug' => Str::slug('studio-tables'), 'category_id' => $administrationCategory->id, 'order' => 21, 'disable' => true],
            ['name' => 'studio-storage', 'description' => json_encode(['fr' => 'Explorez les buckets et les fichiers du stockage : envoi, dossiers, aperçu, téléchargement et politiques RLS.', 'en' => 'Browse the storage buckets and files: upload, folders, preview, download and RLS policies.', 'pt' => 'Explore os buckets e os ficheiros do armazenamento: envio, pastas, pré-visualização, transferência e políticas RLS.']), 'icon' => 'folder_open', 'color' => '#ea580c', 'route' => '/index/studio/storage', 'roles' => json_encode(['admin']), 'slug' => Str::slug('studio-storage'), 'category_id' => $administrationCategory->id, 'order' => 15, 'disable' => true],

            ['name' => 'studio-ops', 'description' => json_encode(['fr' => "Réglages d'authentification, journaux unifiés, historique des jobs, tâches planifiées (cron) et webhooks de la plateforme.", 'en' => 'Auth settings, unified logs, job history, scheduled tasks (cron) and webhooks of the platform.', 'pt' => 'Definições de autenticação, registos unificados, histórico de jobs, tarefas agendadas (cron) e webhooks da plataforma.']), 'icon' => 'tune', 'color' => '#7c3aed', 'route' => '/index/studio/ops', 'roles' => json_encode(['admin']), 'slug' => Str::slug('studio-ops'), 'category_id' => $administrationCategory->id, 'order' => 16, 'disable' => true],

            // Autorisation Category
            ['name' => 'roles', 'description' => json_encode(['fr' => 'Définissez et gérez les rôles utilisateurs avec leurs permissions spécifiques pour contrôler les accès.', 'en' => 'Define and manage user roles with specific permissions to control access.', 'pt' => 'Defina e gira as funções dos utilizadores com as suas permissões específicas para controlar o acesso.']), 'icon' => 'lock', 'color' => '#4f46e5', 'route' => '/index/role', 'roles' => json_encode(['admin']), 'slug' => Str::slug('roles'), 'category_id' => $autorisationCategory->id, 'order' => 17, 'disable' => true],
            ['name' => 'permissions', 'description' => json_encode(['fr' => "Configurez les permissions et droits d'accès pour chaque fonctionnalité de l'application.", 'en' => 'Configure permissions and access rights for each application functionality.', 'pt' => 'Configure as permissões e direitos de acesso para cada funcionalidade da aplicação.']), 'icon' => 'security', 'color' => '#db2777', 'route' => '/index/permission', 'roles' => json_encode(['admin']), 'slug' => Str::slug('permissions'), 'category_id' => $autorisationCategory->id, 'order' => 18, 'disable' => true],
        ];

        Menu::upsert(
            $menus,
            ['slug'],
            ['name', 'description', 'icon', 'color', 'route', 'roles', 'category_id', 'order', 'disable']
        );
    }
}
