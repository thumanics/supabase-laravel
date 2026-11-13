<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Menu;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * The built-in sidebar entries, grouped as the sidebar shows them
 * (Général, Données, Accès, Automatisation, Exploitation).
 *
 * Re-seeding upserts them by `slug` instead of truncating the table: the
 * `menus` table also holds the entries ModuleMenuSynchronizer writes for the
 * runtime modules, and those must survive a re-seed. A built-in entry gets its
 * seeded values back; every other row is left untouched.
 *
 * An installed database gets the same groups and entries from the migration
 * `2026_11_11_100000_group_sidebar_menus` (a frozen copy of this list): add
 * an entry here AND in a new migration.
 */
class MenuSeeder extends Seeder
{
    /**
     * Built-in entries that no longer exist: `studio-ops` was one entry for
     * the five operation screens, each of which now has its own.
     */
    public const RETIRED = ['studio-ops'];

    public function run(): void
    {
        $user = ['user', 'admin'];
        $admin = ['admin'];

        // [group, slug, icon, color, route, roles, order, descriptions]
        $entries = [
            ['Général', 'home', 'home', '#dc2626', '/index', $user, 1, ['fr' => "Page d'accueil du tableau de bord avec un aperçu des statistiques clés et des informations importantes.", 'en' => 'Dashboard homepage with an overview of key statistics and important information.', 'pt' => 'Página inicial do painel com uma visão geral das principais estatísticas e informações importantes.']],
            ['Général', 'analytics', 'book', '#2563eb', '/index/dashboard', $admin, 2, ['fr' => "Consultez les analyses et statistiques détaillées de l'application.", 'en' => 'View detailed application analytics and statistics.', 'pt' => 'Veja as análises e estatísticas detalhadas da aplicação.']],
            ['Général', 'notifications', 'event', '#16a34a', '/index/notifications/all', $user, 3, ['fr' => "L'historique des notifications qui vous ont été adressées est disponible via ce lien.", 'en' => 'The history of the notifications addressed to you is available via this link.', 'pt' => 'O histórico das notificações que lhe foram enviadas está disponível através deste link.']],
            // Chat (phase 10): every account talks; also added to an installed database by the migration add_chat_sidebar_menu.
            ['Général', 'chat', 'forum', '#4f46e5', '/index/chat', $user, 4, ['fr' => 'Discutez en temps réel : canaux publics et privés, messages directs, fichiers et mentions.', 'en' => 'Talk in real time: public and private channels, direct messages, files and mentions.', 'pt' => 'Converse em tempo real: canais públicos e privados, mensagens diretas, ficheiros e menções.']],
            ['Général', 'settings', 'settings', '#4b5563', '/index/settings', $user, 9, ['fr' => "Gérez les paramètres de votre compte, vos préférences et les configurations de l'application.", 'en' => 'Manage your account settings, preferences, and application configurations.', 'pt' => 'Gira as configurações da sua conta, preferências e configurações da aplicação.']],

            // Studio: the generic table editor over /rest/v1 and the storage explorer.
            ['Données', 'studio-tables', 'table_chart', '#0891b2', '/index/studio/tables', $admin, 10, ['fr' => "Parcourez et modifiez les tables exposées par l'API de données, sous vos propres politiques RLS.", 'en' => 'Browse and edit the tables exposed by the Data API, under your own RLS policies.', 'pt' => 'Explore e edite as tabelas expostas pela API de dados, sob as suas próprias políticas RLS.']],
            ['Données', 'studio-storage', 'folder_open', '#ea580c', '/index/studio/storage', $admin, 11, ['fr' => 'Explorez les buckets et les fichiers du stockage : envoi, dossiers, aperçu, téléchargement et politiques RLS.', 'en' => 'Browse the storage buckets and files: upload, folders, preview, download and RLS policies.', 'pt' => 'Explore os buckets e os ficheiros do armazenamento: envio, pastas, pré-visualização, transferência e políticas RLS.']],

            ['Données', 'studio-vector', 'hub', '#7c3aed', '/index/studio/vector', $admin, 12, ['fr' => 'Collections de vecteurs (embeddings) et recherche par similarité.', 'en' => 'Vector collections (embeddings) and similarity search.', 'pt' => 'Coleções de vetores (embeddings) e pesquisa por semelhança.']],

            ['Accès', 'users', 'person', '#0d9488', '/index/users', $admin, 20, ['fr' => 'Gérez les utilisateurs de la plateforme : création, modification, suppression et attribution des rôles.', 'en' => 'Manage platform users: creation, modification, deletion, and role assignment.', 'pt' => 'Gira os utilizadores da plataforma: criação, modificação, exclusão e atribuição de funções.']],
            ['Accès', 'roles', 'lock', '#4f46e5', '/index/role', $admin, 21, ['fr' => 'Définissez et gérez les rôles utilisateurs avec leurs permissions spécifiques pour contrôler les accès.', 'en' => 'Define and manage user roles with specific permissions to control access.', 'pt' => 'Defina e gira as funções dos utilizadores com as suas permissões específicas para controlar o acesso.']],
            ['Accès', 'permissions', 'security', '#db2777', '/index/permission', $admin, 22, ['fr' => "Configurez les permissions et droits d'accès pour chaque fonctionnalité de l'application.", 'en' => 'Configure permissions and access rights for each application functionality.', 'pt' => 'Configure as permissões e direitos de acesso para cada funcionalidade da aplicação.']],
            ['Accès', 'studio-auth', 'vpn_key', '#7c3aed', '/index/studio/ops/auth-settings', $admin, 23, ['fr' => "Réglages d'authentification : inscription, second facteur, sessions et fournisseurs de connexion.", 'en' => 'Authentication settings: sign-up, second factor, sessions and sign-in providers.', 'pt' => 'Definições de autenticação: registo, segundo fator, sessões e fornecedores de início de sessão.']],

            ['Automatisation', 'studio-realtime', 'bolt', '#f59e0b', '/index/studio/realtime', $admin, 30, ['fr' => 'Temps réel : canaux, connexions en cours et réglages de diffusion.', 'en' => 'Realtime: channels, live connections and broadcast settings.', 'pt' => 'Tempo real: canais, ligações em curso e definições de difusão.']],
            ['Automatisation', 'studio-cron', 'schedule', '#0891b2', '/index/studio/ops/cron', $admin, 31, ['fr' => 'Tâches planifiées (cron) de la plateforme et historique de leurs exécutions.', 'en' => 'Scheduled tasks (cron) of the platform and the history of their runs.', 'pt' => 'Tarefas agendadas (cron) da plataforma e histórico das suas execuções.']],
            ['Automatisation', 'studio-webhooks', 'link', '#16a34a', '/index/studio/ops/webhooks', $admin, 32, ['fr' => 'Webhooks sortants déclenchés par les changements de données, et leurs livraisons.', 'en' => 'Outgoing webhooks fired by data changes, and their deliveries.', 'pt' => 'Webhooks de saída acionados pelas alterações de dados, e as suas entregas.']],

            ['Exploitation', 'studio-logs', 'receipt_long', '#9333ea', '/index/studio/ops/logs', $admin, 40, ['fr' => 'Journaux unifiés de la plateforme : API, authentification, stockage et jobs.', 'en' => 'Unified logs of the platform: API, authentication, storage and jobs.', 'pt' => 'Registos unificados da plataforma: API, autenticação, armazenamento e jobs.']],
            ['Exploitation', 'studio-jobs', 'work_history', '#ea580c', '/index/studio/ops/jobs', $admin, 41, ['fr' => "Historique des jobs de la file d'attente, avec relance des jobs en échec.", 'en' => 'History of the queued jobs, with retry of the failed ones.', 'pt' => 'Histórico dos jobs da fila, com repetição dos que falharam.']],
            ['Exploitation', 'studio-backups', 'backup', '#0d9488', '/index/studio/backups', $admin, 42, ['fr' => 'Sauvegardes de la base de données et des fichiers : planification, historique et restauration.', 'en' => 'Backups of the database and the files: schedule, history and restore.', 'pt' => 'Cópias de segurança da base de dados e dos ficheiros: agendamento, histórico e restauro.']],
            ['Exploitation', 'logs', 'bar_chart', '#9333ea', '/index/log', $admin, 43, ['fr' => "Consultez l'historique complet des activités et actions effectuées sur la plateforme pour un suivi détaillé.", 'en' => 'Consult the complete history of activities and actions performed on the platform for detailed monitoring.', 'pt' => 'Consulte o histórico completo de atividades e ações realizadas na plataforma para um acompanhamento detalhado.']],
            ['Exploitation', 'managemenu', 'menu', '#0891b2', '/index/managemenu', $admin, 44, ['fr' => "Configurez et organisez les menus de navigation de l'application selon vos besoins.", 'en' => "Configure and organize the application's navigation menus according to your needs.", 'pt' => 'Configure e organize os menus de navegação da aplicação de acordo com as suas necessidades.']],
            ['Exploitation', 'categories', 'category', '#f59e0b', '/index/category', $admin, 45, ['fr' => 'Créez et gérez les catégories pour organiser et classifier les différents éléments de la plateforme.', 'en' => 'Create and manage categories to organize and classify the different elements of the platform.', 'pt' => 'Crie e gira categorias para organizar e classificar os diferentes elementos da plataforma.']],
        ];

        $categories = Category::query()->pluck('id', 'name');

        $menus = [];
        foreach ($entries as [$group, $slug, $icon, $color, $route, $roles, $order, $description]) {
            if (! isset($categories[$group])) {
                throw new RuntimeException("Category [{$group}] is missing: run CategorySeeder first.");
            }

            $menus[] = [
                'name' => $slug,
                'slug' => $slug,
                'description' => json_encode($description),
                'icon' => $icon,
                'color' => $color,
                'route' => $route,
                'roles' => json_encode($roles),
                'category_id' => $categories[$group],
                'order' => $order,
                'disable' => true,
            ];
        }

        Menu::upsert(
            $menus,
            ['slug'],
            ['name', 'description', 'icon', 'color', 'route', 'roles', 'category_id', 'order', 'disable']
        );

        Menu::query()->whereIn('slug', self::RETIRED)->delete();
    }
}
