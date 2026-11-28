<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entries of Studio > API docs (Données group, order 27) and
 * Studio > API keys (Accès group, order 44). Nothing is done on a database
 * without menus (fresh install: the seeders create them) or where an entry
 * already exists.
 */
return new class extends Migration
{
    /**
     * @return list<array{slug: string, route: string, icon: string, color: string, order: int, near: list<string>, description: array<string, string>}>
     */
    private function entries(): array
    {
        return [
            [
                'slug' => 'studio-api-docs',
                'route' => '/index/studio/api-docs',
                'icon' => 'menu_book',
                'color' => '#0891b2',
                'order' => 27,
                'near' => ['studio-sql', 'studio-policies', 'studio-tables', 'studio-database'],
                'description' => [
                    'fr' => 'Documentation de l’API de données : tables et fonctions, colonnes, et exemples prêts à copier (supabase-js, curl).',
                    'en' => 'Data API documentation: tables and functions, columns, and ready-to-copy examples (supabase-js, curl).',
                    'pt' => 'Documentação da API de dados: tabelas e funções, colunas e exemplos prontos a copiar (supabase-js, curl).',
                ],
            ],
            [
                'slug' => 'studio-api-keys',
                'route' => '/index/studio/api-keys',
                'icon' => 'vpn_key',
                'color' => '#b45309',
                'order' => 44,
                'near' => ['studio-vault', 'studio-email-templates', 'studio-sms', 'studio-auth'],
                'description' => [
                    'fr' => 'Clés d’API du projet (publiable et secrète), URL de l’API et JWKS ; la clé n’est affichée qu’une fois.',
                    'en' => 'Project API keys (publishable and secret), API and JWKS URLs; a key is shown only once.',
                    'pt' => 'Chaves de API do projeto (publicável e secreta), URL da API e JWKS; a chave só é mostrada uma vez.',
                ],
            ],
        ];
    }

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        foreach ($this->entries() as $entry) {
            $near = DB::table('menus')->whereIn('slug', $entry['near'])->orderBy('order')->first();

            if ($near === null || DB::table('menus')->where('slug', $entry['slug'])->orWhere('route', $entry['route'])->exists()) {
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
