<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Menu;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * The built-in sidebar entries, grouped as the sidebar shows them
 * (Général, Données, Accès, Automatisation, Exploitation), every studio
 * screen included: a fresh install (migrate:fresh --seed) gets the same
 * sidebar as an installed and migrated database, nothing to add by hand.
 *
 * Re-seeding upserts them by `slug` instead of truncating the table: the
 * `menus` table also holds the entries ModuleMenuSynchronizer writes for the
 * runtime modules, and those must survive a re-seed. A built-in entry gets its
 * seeded values back; every other row is left untouched.
 *
 * An installed database gets each entry from a migration (the grouping one,
 * `2026_11_11_100000_group_sidebar_menus`, then one per new screen), and
 * those migrations do nothing on an empty `menus` table: add a new screen
 * here AND in a new migration.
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
            ['Général', 'home', 'home', '#dc2626', '/index', $user, 1, ['fr' => 'Page d\'accueil du tableau de bord avec un aperçu des statistiques clés et des informations importantes.', 'en' => 'Dashboard homepage with an overview of key statistics and important information.', 'pt' => 'Página inicial do painel com uma visão geral das principais estatísticas e informações importantes.']],
            ['Général', 'analytics', 'book', '#2563eb', '/index/dashboard', $admin, 2, ['fr' => 'Consultez les analyses et statistiques détaillées de l\'application.', 'en' => 'View detailed application analytics and statistics.', 'pt' => 'Veja as análises e estatísticas detalhadas da aplicação.']],
            ['Général', 'notifications', 'event', '#16a34a', '/index/notifications/all', $user, 3, ['fr' => 'L\'historique des notifications qui vous ont été adressées est disponible via ce lien.', 'en' => 'The history of the notifications addressed to you is available via this link.', 'pt' => 'O histórico das notificações que lhe foram enviadas está disponível através deste link.']],
            ['Général', 'chat', 'forum', '#4f46e5', '/index/chat', $user, 4, ['fr' => 'Discutez en temps réel : canaux publics et privés, messages directs, fichiers et mentions.', 'en' => 'Talk in real time: public and private channels, direct messages, files and mentions.', 'pt' => 'Converse em tempo real: canais públicos e privados, mensagens diretas, ficheiros e menções.']],
            ['Général', 'settings', 'settings', '#4b5563', '/index/settings', $user, 9, ['fr' => 'Gérez les paramètres de votre compte, vos préférences et les configurations de l\'application.', 'en' => 'Manage your account settings, preferences, and application configurations.', 'pt' => 'Gira as configurações da sua conta, preferências e configurações da aplicação.']],
            ['Général', 'offline-sync', 'sync', '#0d9488', '/index/settings/sync', $user, 10, ['fr' => 'Données gardées sur l’appareil, modifications en attente d’envoi et conflits du mode hors ligne.', 'en' => 'Data kept on the device, changes waiting to be sent and conflicts of the offline mode.', 'pt' => 'Dados guardados no dispositivo, alterações por enviar e conflitos do modo offline.']],

            ['Données', 'studio-tables', 'table_chart', '#0891b2', '/index/studio/tables', $admin, 11, ['fr' => 'Parcourez et modifiez les tables exposées par l\'API de données, sous vos propres politiques RLS.', 'en' => 'Browse and edit the tables exposed by the Data API, under your own RLS policies.', 'pt' => 'Explore e edite as tabelas expostas pela API de dados, sob as suas próprias políticas RLS.']],
            ['Données', 'studio-sql', 'terminal', '#0891b2', '/index/studio/sql', $admin, 12, ['fr' => 'Interrogez la base en SQL : lecture seule par défaut, une requête à la fois, chaque exécution journalisée.', 'en' => 'Query the database in SQL: read only by default, one statement at a time, every run logged.', 'pt' => 'Consulte a base em SQL: só de leitura por omissão, uma instrução de cada vez, cada execução registada.']],
            ['Données', 'studio-storage', 'folder_open', '#ea580c', '/index/studio/storage', $admin, 13, ['fr' => 'Explorez les buckets et les fichiers du stockage : envoi, dossiers, aperçu, téléchargement et politiques RLS.', 'en' => 'Browse the storage buckets and files: upload, folders, preview, download and RLS policies.', 'pt' => 'Explore os buckets e os ficheiros do armazenamento: envio, pastas, pré-visualização, transferência e políticas RLS.']],
            ['Données', 'studio-vector', 'hub', '#7c3aed', '/index/studio/vector', $admin, 14, ['fr' => 'Collections de vecteurs (embeddings) et recherche par similarité.', 'en' => 'Vector collections (embeddings) and similarity search.', 'pt' => 'Coleções de vetores (embeddings) e pesquisa por semelhança.']],
            ['Données', 'studio-policies', 'policy', '#0891b2', '/index/studio/policies', $admin, 15, ['fr' => 'Consultez et gérez les règles de sécurité des lignes (RLS) de chaque table.', 'en' => 'Read and manage the row level security (RLS) policies of each table.', 'pt' => 'Consulte e gira as regras de segurança das linhas (RLS) de cada tabela.']],
            ['Données', 'studio-sso', 'key', '#7c3aed', '/index/studio/ops/sso-providers', $admin, 16, ['fr' => 'Déclarez les fournisseurs d\'identité de vos organisations (OpenID Connect, SAML).', 'en' => 'Declare the identity providers of your organisations (OpenID Connect, SAML).', 'pt' => 'Declare os fornecedores de identidade das suas organizações (OpenID Connect, SAML).']],
            ['Données', 'studio-database', 'dns', '#0891b2', '/index/studio/ops/database', $admin, 17, ['fr' => 'Suivez l\'archivage des WAL (restauration à un instant donné) et la réplique.', 'en' => 'Follow the WAL archiving (point-in-time restore) and the replica.', 'pt' => 'Acompanhe o arquivo dos WAL (restauro para um instante) e a réplica.']],
            ['Données', 'studio-connections', 'lan', '#0d9488', '/index/studio/connections', $admin, 18, ['fr' => 'Voyez les connexions ouvertes à la base, leurs requêtes et ce qui les bloque.', 'en' => 'See the open connections to the database, their queries and what blocks them.', 'pt' => 'Veja as ligações abertas à base de dados, as suas consultas e o que as bloqueia.']],
            ['Données', 'studio-advisor', 'health_and_safety', '#dc2626', '/index/studio/advisor', $admin, 19, ['fr' => 'Conseils de sécurité et de performance calculés à partir du catalogue de la base.', 'en' => 'Security and performance advice computed from the catalogs of the database.', 'pt' => 'Conselhos de segurança e desempenho calculados a partir do catálogo da base de dados.']],
            ['Données', 'studio-reports', 'query_stats', '#4f46e5', '/index/studio/reports', $admin, 20, ['fr' => 'Trafic de l’API, base de données, tâches et temps réel : l’état de santé en un coup d’œil.', 'en' => 'API traffic, database, jobs and realtime: the health of the installation at a glance.', 'pt' => 'Tráfego da API, base de dados, tarefas e tempo real: a saúde da instalação num relance.']],
            ['Données', 'studio-log-drains', 'upload_file', '#4f46e5', '/index/studio/log-drains', $admin, 21, ['fr' => 'Envoi des journaux de l’application et de l’audit vers HTTP, Loki, Sentry ou un bucket S3.', 'en' => 'Ship application logs and the audit trail to HTTP, Loki, Sentry or an S3 bucket.', 'pt' => 'Envio dos registos da aplicação e da auditoria para HTTP, Loki, Sentry ou um bucket S3.']],
            ['Données', 'studio-payments', 'payments', '#16a34a', '/index/studio/payments', $admin, 22, ['fr' => 'Paiements mobile money : état des fournisseurs, journal des paiements, remboursements et paiement de test.', 'en' => 'Mobile money payments: provider status, payment log, refunds and test payment.', 'pt' => 'Pagamentos mobile money: estado dos fornecedores, registo dos pagamentos, reembolsos e pagamento de teste.']],
            ['Données', 'studio-accounting', 'account_balance', '#0f766e', '/index/studio/accounting', $admin, 23, ['fr' => 'Comptabilité SYSCOHADA : écritures, plan comptable, journaux, règles de génération, clôture des périodes et exports (journal, grand livre, balance).', 'en' => 'SYSCOHADA accounting: entries, chart of accounts, journals, posting rules, period closing and exports (journal, ledger, trial balance).', 'pt' => 'Contabilidade SYSCOHADA: lançamentos, plano de contas, diários, regras de geração, encerramento de períodos e exportações (diário, razão, balancete).']],
            ['Données', 'studio-branches', 'call_split', '#0891b2', '/index/studio/branches', $admin, 24, ['fr' => 'Branches de base de données : testez un changement de schéma sur une copie, comparez-la puis fusionnez-la dans la base principale.', 'en' => 'Database branches: try a schema change on a copy, compare it, then merge it into the main database.', 'pt' => 'Ramos da base de dados: teste uma alteração de esquema numa cópia, compare-a e depois funda-a na base principal.']],
            ['Données', 'studio-api-docs', 'menu_book', '#0891b2', '/index/studio/api-docs', $admin, 27, ['fr' => 'Documentation de l’API de données : tables et fonctions, colonnes, et exemples prêts à copier (supabase-js, curl).', 'en' => 'Data API documentation: tables and functions, columns, and ready-to-copy examples (supabase-js, curl).', 'pt' => 'Documentação da API de dados: tabelas e funções, colunas e exemplos prontos a copiar (supabase-js, curl).']],
            ['Données', 'studio-roles', 'badge', '#0d9488', '/index/studio/roles', $admin, 25, ['fr' => 'Rôles PostgreSQL : connexion, droits, limite de connexions et appartenance ; création et suppression si l’installation l’autorise.', 'en' => 'PostgreSQL roles: login, privileges, connection limit and membership; create and drop when the installation allows it.', 'pt' => 'Papéis PostgreSQL: início de sessão, privilégios, limite de ligações e pertença; criação e remoção se a instalação o permitir.']],
            ['Données', 'studio-extensions', 'extension', '#7c3aed', '/index/studio/extensions', $admin, 26, ['fr' => 'Extensions PostgreSQL : version installée, schéma, activation et désactivation si l’installation l’autorise.', 'en' => 'PostgreSQL extensions: installed version, schema, enable and disable when the installation allows it.', 'pt' => 'Extensões PostgreSQL: versão instalada, esquema, ativação e desativação se a instalação o permitir.']],
            ['Données', 'studio-functions', 'functions', '#4f46e5', '/index/studio/functions', $admin, 28, ['fr' => 'Fonctions et procédures de la base : signature, langage, volatilité, définition ; création et suppression si l’installation l’autorise.', 'en' => 'Database functions and procedures: signature, language, volatility, definition; create and drop when the installation allows it.', 'pt' => 'Funções e procedimentos da base de dados: assinatura, linguagem, volatilidade, definição; criação e remoção se a instalação o permitir.']],
            ['Données', 'studio-triggers', 'bolt', '#f59e0b', '/index/studio/triggers', $admin, 29, ['fr' => 'Triggers des tables : moment, événements, fonction appelée ; activation, désactivation, création et suppression si l’installation l’autorise.', 'en' => 'Table triggers: timing, events, function called; enable, disable, create and drop when the installation allows it.', 'pt' => 'Triggers das tabelas: momento, eventos, função chamada; ativação, desativação, criação e remoção se a instalação o permitir.']],

            ['Accès', 'users', 'person', '#0d9488', '/index/users', $admin, 30, ['fr' => 'Gérez les utilisateurs de la plateforme : création, modification, suppression et attribution des rôles.', 'en' => 'Manage platform users: creation, modification, deletion, and role assignment.', 'pt' => 'Gira os utilizadores da plataforma: criação, modificação, exclusão e atribuição de funções.']],
            ['Accès', 'roles', 'lock', '#4f46e5', '/index/role', $admin, 31, ['fr' => 'Définissez et gérez les rôles utilisateurs avec leurs permissions spécifiques pour contrôler les accès.', 'en' => 'Define and manage user roles with specific permissions to control access.', 'pt' => 'Defina e gira as funções dos utilizadores com as suas permissões específicas para controlar o acesso.']],
            ['Accès', 'permissions', 'security', '#db2777', '/index/permission', $admin, 32, ['fr' => 'Configurez les permissions et droits d\'accès pour chaque fonctionnalité de l\'application.', 'en' => 'Configure permissions and access rights for each application functionality.', 'pt' => 'Configure as permissões e direitos de acesso para cada funcionalidade da aplicação.']],
            ['Accès', 'studio-auth', 'vpn_key', '#7c3aed', '/index/studio/ops/auth-settings', $admin, 33, ['fr' => 'Réglages d\'authentification : inscription, second facteur, sessions et fournisseurs de connexion.', 'en' => 'Authentication settings: sign-up, second factor, sessions and sign-in providers.', 'pt' => 'Definições de autenticação: registo, segundo fator, sessões e fornecedores de início de sessão.']],
            ['Accès', 'studio-sms', 'sms', '#0891b2', '/index/studio/sms', $admin, 34, ['fr' => 'Envoi des SMS : état des passerelles, journal des messages, SMS de test et rapports de livraison.', 'en' => 'Text messages: gateway status, message log, test message and delivery reports.', 'pt' => 'Envio de SMS: estado dos gateways, registo das mensagens, SMS de teste e relatórios de entrega.']],
            ['Accès', 'studio-email-templates', 'mail', '#e11d48', '/index/studio/email-templates', $admin, 35, ['fr' => 'Modifiez les e-mails envoyés par la plateforme (confirmation, lien magique, code, mot de passe, alertes) dans chaque langue, avec aperçu et envoi de test.', 'en' => 'Edit the e-mails the platform sends (confirmation, magic link, code, password, alerts) in each language, with preview and test send.', 'pt' => 'Edite os e-mails enviados pela plataforma (confirmação, link mágico, código, palavra-passe, alertas) em cada idioma, com pré-visualização e envio de teste.']],
            ['Accès', 'studio-vault', 'key', '#b45309', '/index/studio/vault', $admin, 36, ['fr' => 'Coffre de secrets : clés d’API et mots de passe des intégrations, chiffrés, versionnés et journalisés, jamais affichés sans ré-authentification.', 'en' => 'Secrets vault: API keys and passwords of the integrations, encrypted, versioned and logged, never shown without re-authentication.', 'pt' => 'Cofre de segredos: chaves de API e palavras-passe das integrações, cifradas, versionadas e registadas, nunca mostradas sem nova autenticação.']],
            ['Accès', 'studio-oauth', 'apps', '#7c3aed', '/index/studio/oauth', $admin, 37, ['fr' => 'Applications OAuth : clients autorisés à demander un accès au nom des utilisateurs (assistants MCP, applications tierces).', 'en' => 'OAuth applications: clients allowed to ask for access on behalf of users (MCP assistants, third-party apps).', 'pt' => 'Aplicações OAuth: clientes autorizados a pedir acesso em nome dos utilizadores (assistentes MCP, aplicações de terceiros).']],
            ['Accès', 'studio-auth-hooks', 'webhook', '#0891b2', '/index/studio/auth-hooks', $admin, 38, ['fr' => 'Hooks d’authentification : une fonction PostgreSQL ou un webhook signé décide d’une inscription, complète le jeton d’accès, suit les connexions ou envoie les e-mails et les SMS.', 'en' => 'Auth hooks: a PostgreSQL function or a signed webhook decides on a sign-up, completes the access token, follows the sign-ins or sends the e-mails and text messages.', 'pt' => 'Hooks de autenticação: uma função PostgreSQL ou um webhook assinado decide um registo, completa o token de acesso, acompanha os inícios de sessão ou envia os e-mails e os SMS.']],
            ['Accès', 'studio-identity-providers', 'badge', '#4f46e5', '/index/studio/identity-providers', $admin, 39, ['fr' => 'Fournisseurs d’identité : connexion « Se connecter avec … » par OpenID Connect, et émetteurs de jetons tiers (Firebase, Auth0, Clerk, Cognito…) acceptés par l’API de données et le stockage.', 'en' => 'Identity providers: “Sign in with …” through OpenID Connect, and third-party token issuers (Firebase, Auth0, Clerk, Cognito…) accepted by the Data API and the storage.', 'pt' => 'Fornecedores de identidade: início de sessão «Entrar com …» por OpenID Connect, e emissores de tokens de terceiros (Firebase, Auth0, Clerk, Cognito…) aceites pela API de dados e pelo armazenamento.']],
            ['Accès', 'studio-api-keys', 'vpn_key', '#b45309', '/index/studio/api-keys', $admin, 44, ['fr' => 'Clés d’API du projet (publiable et secrète), URL de l’API et JWKS ; la clé n’est affichée qu’une fois.', 'en' => 'Project API keys (publishable and secret), API and JWKS URLs; a key is shown only once.', 'pt' => 'Chaves de API do projeto (publicável e secreta), URL da API e JWKS; a chave só é mostrada uma vez.']],

            ['Automatisation', 'studio-realtime', 'bolt', '#f59e0b', '/index/studio/realtime', $admin, 40, ['fr' => 'Temps réel : canaux, connexions en cours et réglages de diffusion.', 'en' => 'Realtime: channels, live connections and broadcast settings.', 'pt' => 'Tempo real: canais, ligações em curso e definições de difusão.']],
            ['Automatisation', 'studio-cron', 'schedule', '#0891b2', '/index/studio/ops/cron', $admin, 41, ['fr' => 'Tâches planifiées (cron) de la plateforme et historique de leurs exécutions.', 'en' => 'Scheduled tasks (cron) of the platform and the history of their runs.', 'pt' => 'Tarefas agendadas (cron) da plataforma e histórico das suas execuções.']],
            ['Automatisation', 'studio-webhooks', 'link', '#16a34a', '/index/studio/ops/webhooks', $admin, 42, ['fr' => 'Webhooks sortants déclenchés par les changements de données, et leurs livraisons.', 'en' => 'Outgoing webhooks fired by data changes, and their deliveries.', 'pt' => 'Webhooks de saída acionados pelas alterações de dados, e as suas entregas.']],
            ['Automatisation', 'studio-edge-functions', 'code', '#16a34a', '/index/studio/functions-edge', $admin, 43, ['fr' => 'Edge Functions : fonctions TypeScript (Deno) servies sous /functions/v1, déploiement depuis le Studio ou la CLI, vérification du jeton, appel de test.', 'en' => 'Edge Functions: TypeScript (Deno) functions served under /functions/v1, deployed from the Studio or the CLI, token verification, test call.', 'pt' => 'Edge Functions: funções TypeScript (Deno) servidas em /functions/v1, implementadas a partir do Studio ou da CLI, verificação do token, chamada de teste.']],

            ['Exploitation', 'studio-logs', 'receipt_long', '#9333ea', '/index/studio/ops/logs', $admin, 50, ['fr' => 'Journaux unifiés de la plateforme : API, authentification, stockage et jobs.', 'en' => 'Unified logs of the platform: API, authentication, storage and jobs.', 'pt' => 'Registos unificados da plataforma: API, autenticação, armazenamento e jobs.']],
            ['Exploitation', 'studio-jobs', 'work_history', '#ea580c', '/index/studio/ops/jobs', $admin, 51, ['fr' => 'Historique des jobs de la file d\'attente, avec relance des jobs en échec.', 'en' => 'History of the queued jobs, with retry of the failed ones.', 'pt' => 'Histórico dos jobs da fila, com repetição dos que falharam.']],
            ['Exploitation', 'studio-backups', 'backup', '#0d9488', '/index/studio/backups', $admin, 52, ['fr' => 'Sauvegardes de la base de données et des fichiers : planification, historique et restauration.', 'en' => 'Backups of the database and the files: schedule, history and restore.', 'pt' => 'Cópias de segurança da base de dados e dos ficheiros: agendamento, histórico e restauro.']],
            ['Exploitation', 'studio-alerts', 'notifications_active', '#dc2626', '/index/studio/alerts', $admin, 53, ['fr' => 'Règles d’alerte, canaux de notification, historique et silences.', 'en' => 'Alert rules, notification channels, history and silences.', 'pt' => 'Regras de alerta, canais de notificação, histórico e silêncios.']],
            ['Exploitation', 'studio-configuration', 'tune', '#0d9488', '/index/studio/configuration', $admin, 54, ['fr' => 'Réglages de la plateforme modifiables depuis l’interface : captcha, SMS, sauvegardes, GraphQL, synchronisation, métriques.', 'en' => 'Platform settings changed from the interface: captcha, SMS, backups, GraphQL, sync, metrics.', 'pt' => 'Definições da plataforma alteráveis a partir da interface: captcha, SMS, cópias de segurança, GraphQL, sincronização, métricas.']],
            ['Exploitation', 'studio-features', 'extension', '#4f46e5', '/index/studio/features', $admin, 55, ['fr' => 'Activez ou désactivez chaque brique de la plateforme : les menus correspondants disparaissent aussitôt.', 'en' => 'Turn each brick of the platform on or off: the matching menus disappear at once.', 'pt' => 'Ative ou desative cada peça da plataforma: os menus correspondentes desaparecem de imediato.']],
            ['Exploitation', 'logs', 'bar_chart', '#9333ea', '/index/log', $admin, 56, ['fr' => 'Consultez l\'historique complet des activités et actions effectuées sur la plateforme pour un suivi détaillé.', 'en' => 'Consult the complete history of activities and actions performed on the platform for detailed monitoring.', 'pt' => 'Consulte o histórico completo de atividades e ações realizadas na plataforma para um acompanhamento detalhado.']],
            ['Exploitation', 'managemenu', 'menu', '#0891b2', '/index/managemenu', $admin, 57, ['fr' => 'Configurez et organisez les menus de navigation de l\'application selon vos besoins.', 'en' => 'Configure and organize the application\'s navigation menus according to your needs.', 'pt' => 'Configure e organize os menus de navegação da aplicação de acordo com as suas necessidades.']],
            ['Exploitation', 'categories', 'category', '#f59e0b', '/index/category', $admin, 58, ['fr' => 'Créez et gérez les catégories pour organiser et classifier les différents éléments de la plateforme.', 'en' => 'Create and manage categories to organize and classify the different elements of the platform.', 'pt' => 'Crie e gira categorias para organizar e classificar os diferentes elementos da plataforma.']],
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
