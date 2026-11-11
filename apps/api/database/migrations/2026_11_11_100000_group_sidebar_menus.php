<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Sorts the sidebar of an installed database into the five groups of the
 * studio layout (Général, Données, Accès, Automatisation, Exploitation), so
 * that `php artisan migrate` alone is enough: no re-seed needed.
 *
 * Data only, written with the query builder (no model, no seeder, hence no
 * model event), and idempotent:
 * - the three former groups are renamed in place, the two new ones created;
 *   when a former group and its new name both exist, the former one is
 *   merged into the new one (its entries and modules follow) and removed,
 *   so no empty heading is left behind;
 * - every built-in entry is moved, by slug, to its group and position; its
 *   icon, colour, route and roles are left as the administrator set them,
 *   but its `order` is reset to the built-in one (a custom ordering of the
 *   built-in entries is not kept: the groups changed under it);
 * - a built-in entry of an older install whose slug is null is recognised
 *   by its name, else by its route, and receives its slug;
 * - the built-in entries the database lacks are created (admin only);
 * - the single `studio-ops` entry is removed, each screen has its own now;
 * - an entry whose slug is not listed below (custom menu, runtime module)
 *   is never touched.
 *
 * A database with no menu yet is left alone: the seeders fill it and give
 * the same result (CategorySeeder, MenuSeeder).
 */
return new class extends Migration
{
    /** Former name => current name. */
    private const RENAMED = [
        'Dashboard' => 'Général',
        'Autorisation' => 'Accès',
        'Administration' => 'Exploitation',
    ];

    /** Current name => icon, in display order. */
    private const GROUPS = [
        'Général' => 'dashboard',
        'Données' => 'table_chart',
        'Accès' => 'security',
        'Automatisation' => 'schedule',
        'Exploitation' => 'settings',
    ];

    /** Built-in entry that no longer exists. */
    private const RETIRED = ['studio-ops'];

    /**
     * slug => [group, order, icon, colour, route, roles, descriptions].
     * Group and order apply to every listed entry; the rest only when the
     * entry has to be created.
     */
    private const ENTRIES = [
        'home' => ['Général', 1, 'home', '#dc2626', '/index', ['user', 'admin'], ['fr' => "Page d'accueil du tableau de bord avec un aperçu des statistiques clés et des informations importantes.", 'en' => 'Dashboard homepage with an overview of key statistics and important information.', 'pt' => 'Página inicial do painel com uma visão geral das principais estatísticas e informações importantes.']],
        'analytics' => ['Général', 2, 'book', '#2563eb', '/index/dashboard', ['admin'], ['fr' => "Consultez les analyses et statistiques détaillées de l'application.", 'en' => 'View detailed application analytics and statistics.', 'pt' => 'Veja as análises e estatísticas detalhadas da aplicação.']],
        'notifications' => ['Général', 3, 'event', '#16a34a', '/index/notifications/all', ['user', 'admin'], ['fr' => "L'historique des notifications qui vous ont été adressées est disponible via ce lien.", 'en' => 'The history of the notifications addressed to you is available via this link.', 'pt' => 'O histórico das notificações que lhe foram enviadas está disponível através deste link.']],
        'settings' => ['Général', 9, 'settings', '#4b5563', '/index/settings', ['user', 'admin'], ['fr' => "Gérez les paramètres de votre compte, vos préférences et les configurations de l'application.", 'en' => 'Manage your account settings, preferences, and application configurations.', 'pt' => 'Gira as configurações da sua conta, preferências e configurações da aplicação.']],

        'studio-tables' => ['Données', 10, 'table_chart', '#0891b2', '/index/studio/tables', ['admin'], ['fr' => "Parcourez et modifiez les tables exposées par l'API de données, sous vos propres politiques RLS.", 'en' => 'Browse and edit the tables exposed by the Data API, under your own RLS policies.', 'pt' => 'Explore e edite as tabelas expostas pela API de dados, sob as suas próprias políticas RLS.']],
        'studio-storage' => ['Données', 11, 'folder_open', '#ea580c', '/index/studio/storage', ['admin'], ['fr' => 'Explorez les buckets et les fichiers du stockage : envoi, dossiers, aperçu, téléchargement et politiques RLS.', 'en' => 'Browse the storage buckets and files: upload, folders, preview, download and RLS policies.', 'pt' => 'Explore os buckets e os ficheiros do armazenamento: envio, pastas, pré-visualização, transferência e políticas RLS.']],
        'studio-vector' => ['Données', 12, 'hub', '#7c3aed', '/index/studio/vector', ['admin'], ['fr' => 'Collections de vecteurs (embeddings) et recherche par similarité.', 'en' => 'Vector collections (embeddings) and similarity search.', 'pt' => 'Coleções de vetores (embeddings) e pesquisa por semelhança.']],

        'users' => ['Accès', 20, 'person', '#0d9488', '/index/users', ['admin'], ['fr' => 'Gérez les utilisateurs de la plateforme : création, modification, suppression et attribution des rôles.', 'en' => 'Manage platform users: creation, modification, deletion, and role assignment.', 'pt' => 'Gira os utilizadores da plataforma: criação, modificação, exclusão e atribuição de funções.']],
        'roles' => ['Accès', 21, 'lock', '#4f46e5', '/index/role', ['admin'], ['fr' => 'Définissez et gérez les rôles utilisateurs avec leurs permissions spécifiques pour contrôler les accès.', 'en' => 'Define and manage user roles with specific permissions to control access.', 'pt' => 'Defina e gira as funções dos utilizadores com as suas permissões específicas para controlar o acesso.']],
        'permissions' => ['Accès', 22, 'security', '#db2777', '/index/permission', ['admin'], ['fr' => "Configurez les permissions et droits d'accès pour chaque fonctionnalité de l'application.", 'en' => 'Configure permissions and access rights for each application functionality.', 'pt' => 'Configure as permissões e direitos de acesso para cada funcionalidade da aplicação.']],
        'studio-auth' => ['Accès', 23, 'vpn_key', '#7c3aed', '/index/studio/ops/auth-settings', ['admin'], ['fr' => "Réglages d'authentification : inscription, second facteur, sessions et fournisseurs de connexion.", 'en' => 'Authentication settings: sign-up, second factor, sessions and sign-in providers.', 'pt' => 'Definições de autenticação: registo, segundo fator, sessões e fornecedores de início de sessão.']],

        'studio-realtime' => ['Automatisation', 30, 'bolt', '#f59e0b', '/index/studio/realtime', ['admin'], ['fr' => 'Temps réel : canaux, connexions en cours et réglages de diffusion.', 'en' => 'Realtime: channels, live connections and broadcast settings.', 'pt' => 'Tempo real: canais, ligações em curso e definições de difusão.']],
        'studio-cron' => ['Automatisation', 31, 'schedule', '#0891b2', '/index/studio/ops/cron', ['admin'], ['fr' => 'Tâches planifiées (cron) de la plateforme et historique de leurs exécutions.', 'en' => 'Scheduled tasks (cron) of the platform and the history of their runs.', 'pt' => 'Tarefas agendadas (cron) da plataforma e histórico das suas execuções.']],
        'studio-webhooks' => ['Automatisation', 32, 'link', '#16a34a', '/index/studio/ops/webhooks', ['admin'], ['fr' => 'Webhooks sortants déclenchés par les changements de données, et leurs livraisons.', 'en' => 'Outgoing webhooks fired by data changes, and their deliveries.', 'pt' => 'Webhooks de saída acionados pelas alterações de dados, e as suas entregas.']],

        'studio-logs' => ['Exploitation', 40, 'receipt_long', '#9333ea', '/index/studio/ops/logs', ['admin'], ['fr' => 'Journaux unifiés de la plateforme : API, authentification, stockage et jobs.', 'en' => 'Unified logs of the platform: API, authentication, storage and jobs.', 'pt' => 'Registos unificados da plataforma: API, autenticação, armazenamento e jobs.']],
        'studio-jobs' => ['Exploitation', 41, 'work_history', '#ea580c', '/index/studio/ops/jobs', ['admin'], ['fr' => "Historique des jobs de la file d'attente, avec relance des jobs en échec.", 'en' => 'History of the queued jobs, with retry of the failed ones.', 'pt' => 'Histórico dos jobs da fila, com repetição dos que falharam.']],
        'studio-backups' => ['Exploitation', 42, 'backup', '#0d9488', '/index/studio/backups', ['admin'], ['fr' => 'Sauvegardes de la base de données et des fichiers : planification, historique et restauration.', 'en' => 'Backups of the database and the files: schedule, history and restore.', 'pt' => 'Cópias de segurança da base de dados e dos ficheiros: agendamento, histórico e restauro.']],
        'logs' => ['Exploitation', 43, 'bar_chart', '#9333ea', '/index/log', ['admin'], ['fr' => "Consultez l'historique complet des activités et actions effectuées sur la plateforme pour un suivi détaillé.", 'en' => 'Consult the complete history of activities and actions performed on the platform for detailed monitoring.', 'pt' => 'Consulte o histórico completo de atividades e ações realizadas na plataforma para um acompanhamento detalhado.']],
        'managemenu' => ['Exploitation', 44, 'menu', '#0891b2', '/index/managemenu', ['admin'], ['fr' => "Configurez et organisez les menus de navigation de l'application selon vos besoins.", 'en' => "Configure and organize the application's navigation menus according to your needs.", 'pt' => 'Configure e organize os menus de navegação da aplicação de acordo com as suas necessidades.']],
        'categories' => ['Exploitation', 45, 'category', '#f59e0b', '/index/category', ['admin'], ['fr' => 'Créez et gérez les catégories pour organiser et classifier les différents éléments de la plateforme.', 'en' => 'Create and manage categories to organize and classify the different elements of the platform.', 'pt' => 'Crie e gira categorias para organizar e classificar os diferentes elementos da plataforma.']],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('menus') || ! Schema::hasTable('categories') || DB::table('menus')->doesntExist()) {
            return;
        }

        DB::transaction(function (): void {
            $groups = $this->groupSidebar();
            $this->sortEntries($groups);
            $this->mergeFormerGroups($groups);
            DB::table('menus')->whereIn('slug', self::RETIRED)->delete();
        });
    }

    /**
     * Back to the three former groups: the entries of the two new groups go
     * to Administration and those groups are removed when nothing else uses
     * them. The entries created by up() are kept (they may have been edited
     * since) and `studio-ops` is not recreated.
     */
    public function down(): void
    {
        if (! Schema::hasTable('menus') || ! Schema::hasTable('categories')) {
            return;
        }

        DB::transaction(function (): void {
            foreach (self::RENAMED as $former => $current) {
                if (DB::table('categories')->where('name', $former)->doesntExist()) {
                    DB::table('categories')->where('name', $current)->update(['name' => $former, 'updated_at' => now()]);
                }
            }

            $administration = DB::table('categories')->where('name', 'Administration')->value('id');
            if ($administration === null) {
                return;
            }

            $added = DB::table('categories')->whereIn('name', ['Données', 'Automatisation'])->pluck('id')->all();
            $slugs = array_keys(self::ENTRIES);

            DB::table('menus')->whereIn('category_id', $added)->whereIn('slug', $slugs)
                ->update(['category_id' => $administration, 'updated_at' => now()]);

            foreach ($added as $id) {
                if (DB::table('menus')->where('category_id', $id)->doesntExist()) {
                    DB::table('categories')->where('id', $id)->delete();
                }
            }
        });
    }

    /**
     * Renames the former groups and creates the missing ones. Order, icon,
     * position and navigation type are only written on a group this run
     * creates or renames, as CategorySeeder does.
     *
     * @return array<string, int> group name => id
     */
    private function groupSidebar(): array
    {
        $renamed = [];

        foreach (self::RENAMED as $former => $current) {
            if (DB::table('categories')->where('name', $current)->doesntExist()
                && DB::table('categories')->where('name', $former)->update(['name' => $current, 'updated_at' => now()]) > 0) {
                $renamed[] = $current;
            }
        }

        $ids = [];
        $previousId = null;
        $order = 0;

        foreach (self::GROUPS as $name => $icon) {
            $order++;
            $id = DB::table('categories')->where('name', $name)->value('id');

            if ($id === null || in_array($name, $renamed, true)) {
                $values = [
                    'slug' => $this->freeSlug($name, $id),
                    'order' => $order,
                    'position_reference_id' => $previousId,
                    'position_type' => $previousId === null ? null : 'after',
                    'icon' => $icon,
                    'navigation_type' => 'subheading',
                    'updated_at' => now(),
                ];

                if ($id === null) {
                    $id = DB::table('categories')->insertGetId($values + ['name' => $name, 'created_at' => now()]);
                } else {
                    DB::table('categories')->where('id', $id)->update($values);
                }
            }

            $ids[$name] = (int) $id;
            $previousId = (int) $id;
        }

        return $ids;
    }

    /**
     * Moves the listed entries to their group and creates the missing ones.
     *
     * @param  array<string, int>  $groups
     */
    private function sortEntries(array $groups): void
    {
        foreach (self::ENTRIES as $slug => [$group, $order, $icon, $color, $route, $roles, $description]) {
            $placement = ['category_id' => $groups[$group], 'order' => $order, 'updated_at' => now()];

            if (DB::table('menus')->where('slug', $slug)->update($placement) > 0) {
                continue;
            }

            // Older installs: a built-in row without slug, known by its
            // name or, failing that, by its route. It receives its slug.
            $legacy = DB::table('menus')->whereNull('slug')->where('name', $slug)->value('id')
                ?? DB::table('menus')->whereNull('slug')->where('route', $route)->value('id');

            if ($legacy !== null) {
                DB::table('menus')->where('id', $legacy)->update($placement + ['slug' => $slug]);

                continue;
            }

            // `name` and `route` are unique: a custom entry already holding
            // one of them keeps it, the built-in entry is not forced in.
            if (DB::table('menus')->where('name', $slug)->orWhere('route', $route)->exists()) {
                continue;
            }

            DB::table('menus')->insert($placement + [
                'name' => $slug,
                'slug' => $slug,
                'description' => json_encode($description),
                'icon' => $icon,
                'color' => $color,
                'route' => $route,
                'roles' => json_encode($roles),
                'disable' => 1,
                'created_at' => now(),
            ]);
        }
    }

    /**
     * A former group that could not be renamed because its new name already
     * existed: what it still holds (custom entries, modules, groups placed
     * after it) goes to the new group and the former one is removed.
     *
     * @param  array<string, int>  $groups
     */
    private function mergeFormerGroups(array $groups): void
    {
        foreach (self::RENAMED as $former => $current) {
            $formerId = DB::table('categories')->where('name', $former)->value('id');

            if ($formerId === null || (int) $formerId === $groups[$current]) {
                continue;
            }

            DB::table('menus')->where('category_id', $formerId)
                ->update(['category_id' => $groups[$current], 'updated_at' => now()]);

            if (Schema::hasTable('modules') && Schema::hasColumn('modules', 'category_id')) {
                DB::table('modules')->where('category_id', $formerId)->update(['category_id' => $groups[$current]]);
            }

            DB::table('categories')->where('position_reference_id', $formerId)->where('id', '!=', $groups[$current])
                ->update(['position_reference_id' => $groups[$current]]);
            DB::table('categories')->where('id', $groups[$current])->where('position_reference_id', $formerId)
                ->update(['position_reference_id' => null, 'position_type' => null]);

            DB::table('categories')->where('id', $formerId)->delete();
        }
    }

    /** The slug of the name, suffixed when another group already holds it. */
    private function freeSlug(string $name, ?int $ownId): string
    {
        $base = Str::slug($name);
        $slug = $base;

        for ($suffix = 2; DB::table('categories')->where('slug', $slug)->where('id', '!=', $ownId ?? 0)->exists(); $suffix++) {
            $slug = $base.'-'.$suffix;
        }

        return $slug;
    }
};
