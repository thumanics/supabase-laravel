<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entries of Studio > Roles, Extensions, Functions and Triggers, in
 * the Données group (orders 25, 26, 28 and 29). Nothing is done on a
 * database without menus (fresh install: the seeders create them) or where
 * an entry already exists.
 */
return new class extends Migration
{
    /**
     * @return list<array{slug: string, route: string, icon: string, color: string, order: int, description: array<string, string>}>
     */
    private function entries(): array
    {
        return [
            0 => [
                'slug' => 'studio-roles',
                'route' => '/index/studio/roles',
                'icon' => 'badge',
                'color' => '#0d9488',
                'order' => 25,
                'description' => [
                    'fr' => 'Rôles PostgreSQL : connexion, droits, limite de connexions et appartenance ; création et suppression si l’installation l’autorise.',
                    'en' => 'PostgreSQL roles: login, privileges, connection limit and membership; create and drop when the installation allows it.',
                    'pt' => 'Papéis PostgreSQL: início de sessão, privilégios, limite de ligações e pertença; criação e remoção se a instalação o permitir.',
                ],
            ],
            1 => [
                'slug' => 'studio-extensions',
                'route' => '/index/studio/extensions',
                'icon' => 'extension',
                'color' => '#7c3aed',
                'order' => 26,
                'description' => [
                    'fr' => 'Extensions PostgreSQL : version installée, schéma, activation et désactivation si l’installation l’autorise.',
                    'en' => 'PostgreSQL extensions: installed version, schema, enable and disable when the installation allows it.',
                    'pt' => 'Extensões PostgreSQL: versão instalada, esquema, ativação e desativação se a instalação o permitir.',
                ],
            ],
            2 => [
                'slug' => 'studio-functions',
                'route' => '/index/studio/functions',
                'icon' => 'functions',
                'color' => '#4f46e5',
                'order' => 28,
                'description' => [
                    'fr' => 'Fonctions et procédures de la base : signature, langage, volatilité, définition ; création et suppression si l’installation l’autorise.',
                    'en' => 'Database functions and procedures: signature, language, volatility, definition; create and drop when the installation allows it.',
                    'pt' => 'Funções e procedimentos da base de dados: assinatura, linguagem, volatilidade, definição; criação e remoção se a instalação o permitir.',
                ],
            ],
            3 => [
                'slug' => 'studio-triggers',
                'route' => '/index/studio/triggers',
                'icon' => 'bolt',
                'color' => '#f59e0b',
                'order' => 29,
                'description' => [
                    'fr' => 'Triggers des tables : moment, événements, fonction appelée ; activation, désactivation, création et suppression si l’installation l’autorise.',
                    'en' => 'Table triggers: timing, events, function called; enable, disable, create and drop when the installation allows it.',
                    'pt' => 'Triggers das tabelas: momento, eventos, função chamada; ativação, desativação, criação e remoção se a instalação o permitir.',
                ],
            ],
        ];
    }

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        $near = DB::table('menus')->whereIn('slug', ['studio-sql', 'studio-policies', 'studio-tables', 'studio-database'])->orderBy('order')->first();

        if ($near === null) {
            return;
        }

        foreach ($this->entries() as $entry) {
            if (DB::table('menus')->where('slug', $entry['slug'])->orWhere('route', $entry['route'])->exists()) {
                continue;
            }

            DB::table('menus')->insert([
                'name' => $entry['slug'],
                'slug' => $entry['slug'],
                'description' => json_encode($entry['description']),
                'icon' => $entry['icon'],
                'color' => $entry['color'],
                'route' => $entry['route'],
                'roles' => $near->roles,
                'disable' => 1,
                'category_id' => $near->category_id,
                'order' => $entry['order'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('menus')) {
            return;
        }

        foreach ($this->entries() as $entry) {
            DB::table('menus')->where('slug', $entry['slug'])->where('route', $entry['route'])->delete();
        }
    }
};
