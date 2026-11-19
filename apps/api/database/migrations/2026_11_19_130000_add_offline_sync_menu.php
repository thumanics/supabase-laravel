<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of the offline synchronisation centre (Settings > Sync:
 * local copy, pending changes, conflicts, device storage), for every signed-in
 * account, right after Settings. Nothing is done on a database without menus
 * (fresh install: the seeders create them) or where an entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'offline-sync';

    private const ROUTE = '/index/settings/sync';

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        $settings = DB::table('menus')->where('slug', 'settings')->first();

        if ($settings === null) {
            return;
        }

        if (DB::table('menus')->where('slug', self::SLUG)->orWhere('route', self::ROUTE)->exists()) {
            return;
        }

        DB::table('menus')->insert([
            'name' => self::SLUG,
            'slug' => self::SLUG,
            'description' => json_encode([
                'fr' => 'Données gardées sur l’appareil, modifications en attente d’envoi et conflits du mode hors ligne.',
                'en' => 'Data kept on the device, changes waiting to be sent and conflicts of the offline mode.',
                'pt' => 'Dados guardados no dispositivo, alterações por enviar e conflitos do modo offline.',
            ]),
            'icon' => 'sync',
            'color' => '#0d9488',
            'route' => self::ROUTE,
            'roles' => $settings->roles,
            'disable' => 1,
            'category_id' => $settings->category_id,
            'order' => ((int) $settings->order) + 1,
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
