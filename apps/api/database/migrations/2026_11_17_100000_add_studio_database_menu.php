<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of the database status (Studio > Database: WAL archiving,
 * point in time and replica; administrators), next to the tables. Nothing is done on a database without
 * menus (fresh install: the seeders create them) or where the entry already
 * exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-database';

    private const ROUTE = '/index/studio/ops/database';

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
                'fr' => "Suivez l'archivage des WAL (restauration à un instant donné) et la réplique.",
                'en' => 'Follow the WAL archiving (point-in-time restore) and the replica.',
                'pt' => 'Acompanhe o arquivo dos WAL (restauro para um instante) e a réplica.',
            ]),
            'icon' => 'dns',
            'color' => '#0891b2',
            'route' => self::ROUTE,
            'roles' => json_encode(['admin']),
            'disable' => 1,
            'category_id' => $tables->category_id,
            'order' => ((int) $tables->order) + 4,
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
