<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of Studio > Modules de la plateforme (the bricks an
 * administrator turns on or off; the screen), in the category of the backups,
 * after the alerts.
 * Nothing is done on a database without menus (fresh install: the seeders
 * create them) or where an entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-features';

    private const ROUTE = '/index/studio/features';

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        $backups = DB::table('menus')->where('slug', 'studio-backups')->first();

        if ($backups === null) {
            return;
        }

        if (DB::table('menus')->where('slug', self::SLUG)->orWhere('route', self::ROUTE)->exists()) {
            return;
        }

        DB::table('menus')->insert([
            'name' => self::SLUG,
            'slug' => self::SLUG,
            'description' => json_encode([
                'fr' => 'Activez ou désactivez chaque brique de la plateforme : les menus correspondants disparaissent aussitôt.',
                'en' => 'Turn each brick of the platform on or off: the matching menus disappear at once.',
                'pt' => 'Ative ou desative cada peça da plataforma: os menus correspondentes desaparecem de imediato.',
            ]),
            'icon' => 'extension',
            'color' => '#4f46e5',
            'route' => self::ROUTE,
            'roles' => $backups->roles,
            'disable' => 1,
            'category_id' => $backups->category_id,
            'order' => ((int) $backups->order) + 3,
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
