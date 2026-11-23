<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of Studio > Coffre de secrets, in the Accès group after the
 * e-mail templates (order 36: the group uses 30 to 35). Nothing is done on a
 * database without menus (fresh install: the seeders create them) or where an
 * entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-vault';

    private const ROUTE = '/index/studio/vault';

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        $auth = DB::table('menus')->whereIn('slug', ['studio-email-templates', 'studio-sms', 'studio-auth'])->orderByDesc('order')->first();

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
                'fr' => 'Coffre de secrets : clés d’API et mots de passe des intégrations, chiffrés, versionnés et journalisés, jamais affichés sans ré-authentification.',
                'en' => 'Secrets vault: API keys and passwords of the integrations, encrypted, versioned and logged, never shown without re-authentication.',
                'pt' => 'Cofre de segredos: chaves de API e palavras-passe das integrações, cifradas, versionadas e registadas, nunca mostradas sem nova autenticação.',
            ]),
            'icon' => 'key',
            'color' => '#b45309',
            'route' => self::ROUTE,
            'roles' => $auth->roles,
            'disable' => 1,
            'category_id' => $auth->category_id,
            'order' => 36,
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
