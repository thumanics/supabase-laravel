<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of the single sign-on providers (Studio > SSO providers,
 * administrators), next to the tables. Nothing is done on a database without
 * menus (fresh install: the seeders create them) or where the entry already
 * exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-sso';

    private const ROUTE = '/index/studio/ops/sso-providers';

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
                'fr' => "Déclarez les fournisseurs d'identité de vos organisations (OpenID Connect, SAML).",
                'en' => 'Declare the identity providers of your organisations (OpenID Connect, SAML).',
                'pt' => 'Declare os fornecedores de identidade das suas organizações (OpenID Connect, SAML).',
            ]),
            'icon' => 'key',
            'color' => '#7c3aed',
            'route' => self::ROUTE,
            'roles' => json_encode(['admin']),
            'disable' => 1,
            'category_id' => $tables->category_id,
            'order' => ((int) $tables->order) + 3,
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
