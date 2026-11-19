<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of Studio > Configuration (platform settings changed from the
 * UI instead of the .env), in the category of the backups, right after them.
 * Nothing is done on a database without menus (fresh install: the seeders
 * create them) or where an entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-configuration';

    private const ROUTE = '/index/studio/configuration';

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
                'fr' => 'Réglages de la plateforme modifiables depuis l’interface : captcha, SMS, sauvegardes, GraphQL, synchronisation, métriques.',
                'en' => 'Platform settings changed from the interface: captcha, SMS, backups, GraphQL, sync, metrics.',
                'pt' => 'Definições da plataforma alteráveis a partir da interface: captcha, SMS, cópias de segurança, GraphQL, sincronização, métricas.',
            ]),
            'icon' => 'tune',
            'color' => '#0d9488',
            'route' => self::ROUTE,
            'roles' => $backups->roles,
            'disable' => 1,
            'category_id' => $backups->category_id,
            'order' => ((int) $backups->order) + 1,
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
