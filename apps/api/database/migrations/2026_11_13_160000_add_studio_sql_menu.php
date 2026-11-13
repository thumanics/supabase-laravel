<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of the SQL editor (Studio > SQL, administrators), next to
 * the tables. Nothing is done on a database without menus (fresh install:
 * the seeders create them) or where the entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-sql';

    private const ROUTE = '/index/studio/sql';

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        $tables = DB::table('menus')->where('slug', 'studio-tables')->first();

        if ($tables === null || DB::table('menus')->where('slug', self::SLUG)->orWhere('route', self::ROUTE)->exists()) {
            return;
        }

        DB::table('menus')->insert([
            'name' => self::SLUG,
            'slug' => self::SLUG,
            'description' => json_encode([
                'fr' => 'Interrogez la base en SQL : lecture seule par défaut, une requête à la fois, chaque exécution journalisée.',
                'en' => 'Query the database in SQL: read only by default, one statement at a time, every run logged.',
                'pt' => 'Consulte a base em SQL: só de leitura por omissão, uma instrução de cada vez, cada execução registada.',
            ]),
            'icon' => 'terminal',
            'color' => '#0891b2',
            'route' => self::ROUTE,
            'roles' => json_encode(['admin']),
            'disable' => 1,
            'category_id' => $tables->category_id,
            'order' => ((int) $tables->order) + 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (Schema::hasTable('menus')) {
            DB::table('menus')->where('slug', self::SLUG)->where('route', self::ROUTE)->delete();
        }
    }
};
