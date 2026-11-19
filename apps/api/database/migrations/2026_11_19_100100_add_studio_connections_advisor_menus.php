<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entries of Studio > Connections (sessions of the database) and
 * Studio > Advisor (security and performance findings), administrators
 * only, next to the database status. Nothing is done on a database without
 * menus (fresh install: the seeders create them) or where an entry already
 * exists.
 */
return new class extends Migration
{
    /** @return array<string, array{route: string, icon: string, color: string, order: int, description: array<string, string>}> */
    private function entries(): array
    {
        return [
            'studio-connections' => [
                'route' => '/index/studio/connections',
                'icon' => 'lan',
                'color' => '#0d9488',
                'order' => 5,
                'description' => [
                    'fr' => 'Voyez les connexions ouvertes à la base, leurs requêtes et ce qui les bloque.',
                    'en' => 'See the open connections to the database, their queries and what blocks them.',
                    'pt' => 'Veja as ligações abertas à base de dados, as suas consultas e o que as bloqueia.',
                ],
            ],
            'studio-advisor' => [
                'route' => '/index/studio/advisor',
                'icon' => 'health_and_safety',
                'color' => '#dc2626',
                'order' => 6,
                'description' => [
                    'fr' => 'Conseils de sécurité et de performance calculés à partir du catalogue de la base.',
                    'en' => 'Security and performance advice computed from the catalogs of the database.',
                    'pt' => 'Conselhos de segurança e desempenho calculados a partir do catálogo da base de dados.',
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
