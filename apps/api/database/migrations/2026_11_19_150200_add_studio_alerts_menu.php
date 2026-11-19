<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of Studio > Alerts (rules, channels, history, silences; the
 * screen), in the category of the backups, right after them.
 * Nothing is done on a database without menus (fresh install: the seeders
 * create them) or where an entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-alerts';

    private const ROUTE = '/index/studio/alerts';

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
                'fr' => 'Règles d’alerte, canaux de notification, historique et silences.',
                'en' => 'Alert rules, notification channels, history and silences.',
                'pt' => 'Regras de alerta, canais de notificação, histórico e silêncios.',
            ]),
            'icon' => 'notifications_active',
            'color' => '#dc2626',
            'route' => self::ROUTE,
            'roles' => $backups->roles,
            'disable' => 1,
            'category_id' => $backups->category_id,
            'order' => ((int) $backups->order) + 2,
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
