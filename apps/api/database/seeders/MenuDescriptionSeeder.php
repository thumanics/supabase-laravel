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
                'en' => 'Dashboard homepage with an overview of key statistics and important information.',
                'pt' => 'Página inicial do painel com uma visão geral das principais estatísticas e informações importantes.',
            ],
            'analytics' => [
                'fr' => "Consultez les analyses et statistiques détaillées de l'application.",
                'en' => 'View detailed application analytics and statistics.',
                'pt' => 'Veja as análises e estatísticas detalhadas da aplicação.',
            ],
            'notifications' => [
                'fr' => "L'historique des notifications qui vous ont été adressées est disponible via ce lien.",
                'en' => 'The history of the notifications addressed to you is available via this link.',
                'pt' => 'O histórico das notificações que lhe foram enviadas está disponível através deste link.',
            ],
            'documents' => [
                'fr' => 'Les documents que vous avez déposés sont disponibles ici.',
                'en' => 'The documents you have uploaded are available here.',
                'pt' => 'Os documentos que carregou estão disponíveis aqui.',
            ],
            'settings' => [
                'fr' => "Gérez les paramètres de votre compte, vos préférences et les configurations de l'application.",
                'en' => 'Manage your account settings, preferences, and application configurations.',
                'pt' => 'Gira as configurações da sua conta, preferências e configurações da aplicação.',
            ],
            'logs' => [
                'fr' => "Consultez l'historique complet des activités et actions effectuées sur la plateforme pour un suivi détaillé.",
                'en' => 'Consult the complete history of activities and actions performed on the platform for detailed monitoring.',
                'pt' => 'Consulte o histórico completo de atividades e ações realizadas na plataforma para um acompanhamento detalhado.',
            ],
            'users' => [
                'fr' => 'Gérez les utilisateurs de la plateforme : création, modification, suppression et attribution des rôles.',
                'en' => 'Manage platform users: creation, modification, deletion, and role assignment.',
                'pt' => 'Gira os utilizadores da plataforma: criação, modificação, exclusão e atribuição de funções.',
            ],
            'managemenu' => [
                'fr' => "Configurez et organisez les menus de navigation de l'application selon vos besoins.",
                'en' => "Configure and organize the application's navigation menus according to your needs.",
                'pt' => 'Configure e organize os menus de navegação da aplicação de acordo com as suas necessidades.',
            ],
            'categories' => [
                'fr' => 'Créez et gérez les catégories pour organiser et classifier les différents éléments de la plateforme.',
                'en' => 'Create and manage categories to organize and classify the different elements of the platform.',
                'pt' => 'Crie e gira categorias para organizar e classificar os diferentes elementos da plataforma.',
            ],
            'studio-storage' => [
                'fr' => 'Explorez les buckets et les fichiers du stockage : envoi, dossiers, aperçu, téléchargement et politiques RLS.',
                'en' => 'Browse the storage buckets and files: upload, folders, preview, download and RLS policies.',
                'pt' => 'Explore os buckets e os ficheiros do armazenamento: envio, pastas, pré-visualização, transferência e políticas RLS.',
            ],
            'studio-tables' => [
                'fr' => "Parcourez et modifiez les tables exposées par l'API de données, sous vos propres politiques RLS.",
                'en' => 'Browse and edit the tables exposed by the Data API, under your own RLS policies.',
                'pt' => 'Explore e edite as tabelas expostas pela API de dados, sob as suas próprias políticas RLS.',
            ],
            'studio-auth' => [
                'fr' => "Réglages d'authentification : inscription, second facteur, sessions et fournisseurs de connexion.",
                'en' => 'Authentication settings: sign-up, second factor, sessions and sign-in providers.',
                'pt' => 'Definições de autenticação: registo, segundo fator, sessões e fornecedores de início de sessão.',
            ],
            'studio-cron' => [
                'fr' => 'Tâches planifiées (cron) de la plateforme et historique de leurs exécutions.',
                'en' => 'Scheduled tasks (cron) of the platform and the history of their runs.',
                'pt' => 'Tarefas agendadas (cron) da plataforma e histórico das suas execuções.',
            ],
            'studio-webhooks' => [
                'fr' => 'Webhooks sortants déclenchés par les changements de données, et leurs livraisons.',
                'en' => 'Outgoing webhooks fired by data changes, and their deliveries.',
                'pt' => 'Webhooks de saída acionados pelas alterações de dados, e as suas entregas.',
            ],
            'studio-logs' => [
                'fr' => 'Journaux unifiés de la plateforme : API, authentification, stockage et jobs.',
                'en' => 'Unified logs of the platform: API, authentication, storage and jobs.',
                'pt' => 'Registos unificados da plataforma: API, autenticação, armazenamento e jobs.',
            ],
            'studio-jobs' => [
                'fr' => "Historique des jobs de la file d'attente, avec relance des jobs en échec.",
                'en' => 'History of the queued jobs, with retry of the failed ones.',
                'pt' => 'Histórico dos jobs da fila, com repetição dos que falharam.',
            ],
            'studio-vector' => [
                'fr' => 'Collections de vecteurs (embeddings) et recherche par similarité.',
                'en' => 'Vector collections (embeddings) and similarity search.',
                'pt' => 'Coleções de vetores (embeddings) e pesquisa por semelhança.',
            ],
            'studio-realtime' => [
                'fr' => 'Temps réel : canaux, connexions en cours et réglages de diffusion.',
                'en' => 'Realtime: channels, live connections and broadcast settings.',
                'pt' => 'Tempo real: canais, ligações em curso e definições de difusão.',
            ],
            'studio-backups' => [
                'fr' => 'Sauvegardes de la base de données et des fichiers : planification, historique et restauration.',
                'en' => 'Backups of the database and the files: schedule, history and restore.',
                'pt' => 'Cópias de segurança da base de dados e dos ficheiros: agendamento, histórico e restauro.',
            ],
            'roles' => [
                'fr' => 'Définissez et gérez les rôles utilisateurs avec leurs permissions spécifiques pour contrôler les accès.',
                'en' => 'Define and manage user roles with specific permissions to control access.',
                'pt' => 'Defina e gira as funções dos utilizadores com as suas permissões específicas para controlar o acesso.',
            ],
            'permissions' => [
                'fr' => "Configurez les permissions et droits d'accès pour chaque fonctionnalité de l'application.",
                'en' => 'Configure permissions and access rights for each application functionality.',
                'pt' => 'Configure as permissões e direitos de acesso para cada funcionalidade da aplicação.',
            ],
        ];

        foreach ($descriptions as $menuName => $description) {
            Menu::where('name', $menuName)->update([
                'description' => $description,
            ]);
        }

        $this->command->info('Menu descriptions updated successfully for '.count($descriptions).' menus.');
    }
}
