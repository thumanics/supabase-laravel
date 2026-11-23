<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of Studio > Hooks d'authentification, in the Accès group
 * after the OAuth applications (order 38: the group uses 30 to 37). Nothing
 * is done on a database without menus (fresh install: the seeders create
 * them) or where an entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-auth-hooks';

    private const ROUTE = '/index/studio/auth-hooks';

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        $auth = DB::table('menus')->whereIn('slug', ['studio-oauth', 'studio-vault', 'studio-email-templates', 'studio-sms', 'studio-auth'])->orderByDesc('order')->first();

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
                'fr' => 'Hooks d’authentification : une fonction PostgreSQL ou un webhook signé décide d’une inscription, complète le jeton d’accès, suit les connexions ou envoie les e-mails et les SMS.',
                'en' => 'Auth hooks: a PostgreSQL function or a signed webhook decides on a sign-up, completes the access token, follows the sign-ins or sends the e-mails and text messages.',
                'pt' => 'Hooks de autenticação: uma função PostgreSQL ou um webhook assinado decide um registo, completa o token de acesso, acompanha os inícios de sessão ou envia os e-mails e os SMS.',
            ]),
            'icon' => 'webhook',
            'color' => '#0891b2',
            'route' => self::ROUTE,
            'roles' => $auth->roles,
            'disable' => 1,
            'category_id' => $auth->category_id,
            'order' => 38,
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
