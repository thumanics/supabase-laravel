<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of Studio > Reports (API traffic, database, jobs and
 * realtime health), administrators only, next to the advisor. Nothing is
 * done on a database without menus (fresh install: the seeders create them)
 * or where an entry already exists.
 */
return new class extends Migration
{
    /** @return array<string, array{route: string, icon: string, color: string, order: int, description: array<string, string>}> */
    private function entries(): array
    {
        return [
            'studio-reports' => [
                'route' => '/index/studio/reports',
                'icon' => 'query_stats',
                'color' => '#4f46e5',
                'order' => 7,
                'description' => [
                    'fr' => 'Trafic de l’API, base de données, tâches et temps réel : l’état de santé en un coup d’œil.',
                    'en' => 'API traffic, database, jobs and realtime: the health of the installation at a glance.',
                    'pt' => 'Tráfego da API, base de dados, tarefas e tempo real: a saúde da instalação num relance.',
                ],
            ],
        ];
    }

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        $tables = DB::table('menus')->where('slug', 'studio-tables')->first();

        if ($tables === null) {
            return;
        }

        foreach ($this->entries() as $slug => $entry) {
            if (DB::table('menus')->where('slug', $slug)->orWhere('route', $entry['route'])->exists()) {
                continue;
            }

            DB::table('menus')->insert([
                'name' => $slug,
                'slug' => $slug,
                'description' => json_encode($entry['description']),
                'icon' => $entry['icon'],
                'color' => $entry['color'],
                'route' => $entry['route'],
                'roles' => json_encode(['admin']),
                'disable' => 1,
                'category_id' => $tables->category_id,
                'order' => ((int) $tables->order) + $entry['order'],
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

        foreach ($this->entries() as $slug => $entry) {
            DB::table('menus')->where('slug', $slug)->where('route', $entry['route'])->delete();
        }
    }
};
