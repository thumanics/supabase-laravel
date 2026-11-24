<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of Studio > Branches, in the Données group after the
 * accounting (order 24: the group uses 11 to 23). Nothing is done on a
 * database without menus (fresh install: the seeders create them) or where
 * an entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-branches';

    private const ROUTE = '/index/studio/branches';

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        $data = DB::table('menus')->whereIn('slug', ['studio-sql', 'studio-policies', 'studio-tables', 'studio-database'])->orderBy('order')->first();

        if ($data === null) {
            return;
        }

        if (DB::table('menus')->where('slug', self::SLUG)->orWhere('route', self::ROUTE)->exists()) {
            return;
        }

        DB::table('menus')->insert([
            'name' => self::SLUG,
            'slug' => self::SLUG,
            'description' => json_encode([
                'fr' => 'Branches de base de données : testez un changement de schéma sur une copie, comparez-la puis fusionnez-la dans la base principale.',
                'en' => 'Database branches: try a schema change on a copy, compare it, then merge it into the main database.',
                'pt' => 'Ramos da base de dados: teste uma alteração de esquema numa cópia, compare-a e depois funda-a na base principal.',
            ]),
            'icon' => 'call_split',
            'color' => '#0891b2',
            'route' => self::ROUTE,
            'roles' => $data->roles,
            'disable' => 1,
            'category_id' => $data->category_id,
            'order' => 24,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('menus')) {
            return;
        }

        DB::table('menus')->where('slug', self::SLUG)->where('route', self::ROUTE)->delete();
    }
};
