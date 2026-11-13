<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of the row policies (Studio > Row policies, administrators),
 * next to the tables. Nothing is done on a database without menus (fresh install:
 * the seeders create them) or where the entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-policies';

    private const ROUTE = '/index/studio/policies';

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
                'fr' => 'Consultez et gérez les règles de sécurité des lignes (RLS) de chaque table.',
                'en' => 'Read and manage the row level security (RLS) policies of each table.',
                'pt' => 'Consulte e gira as regras de segurança das linhas (RLS) de cada tabela.',
            ]),
            'icon' => 'policy',
            'color' => '#0891b2',
            'route' => self::ROUTE,
            'roles' => json_encode(['admin']),
            'disable' => 1,
            'category_id' => $tables->category_id,
            'order' => ((int) $tables->order) + 2,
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
