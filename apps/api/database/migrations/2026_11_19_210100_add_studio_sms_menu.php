<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of Studio > SMS (status of the providers, log of the messages,
 * test message), in the Accès group right after the authentication settings
 * (order 34: the group uses 30 to 33).
 * Nothing is done on a database without menus (fresh install: the seeders
 * create them) or where an entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-sms';

    private const ROUTE = '/index/studio/sms';

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        $auth = DB::table('menus')->where('slug', 'studio-auth')->first();

        if ($auth === null) {
            return;
        }

        if (DB::table('menus')->where('slug', self::SLUG)->orWhere('route', self::ROUTE)->exists()) {
            return;
        }

        DB::table('menus')->insert([
            'name' => self::SLUG,
            'slug' => self::SLUG,
            'description' => json_encode([
                'fr' => 'Envoi des SMS : état des passerelles, journal des messages, SMS de test et rapports de livraison.',
                'en' => 'Text messages: gateway status, message log, test message and delivery reports.',
                'pt' => 'Envio de SMS: estado dos gateways, registo das mensagens, SMS de teste e relatórios de entrega.',
            ]),
            'icon' => 'sms',
            'color' => '#0891b2',
            'route' => self::ROUTE,
            'roles' => $auth->roles,
            'disable' => 1,
            'category_id' => $auth->category_id,
            'order' => 34,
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
