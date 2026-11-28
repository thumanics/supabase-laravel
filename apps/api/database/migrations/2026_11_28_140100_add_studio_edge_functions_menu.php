<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of Studio > Edge Functions, in the Automatisation group
 * (order 43). Nothing is done on a database without menus (fresh install:
 * the seeders create them) or where the entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-edge-functions';

    private const ROUTE = '/index/studio/functions-edge';

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        if (DB::table('menus')->where('slug', self::SLUG)->orWhere('route', self::ROUTE)->exists()) {
            return;
        }

        $near = DB::table('menus')->whereIn('slug', ['studio-webhooks', 'studio-cron', 'studio-realtime'])->orderBy('order')->first();

        if ($near === null) {
            return;
        }

        DB::table('menus')->insert([
            'name' => self::SLUG,
            'slug' => self::SLUG,
            'description' => json_encode([
                'fr' => 'Edge Functions : fonctions TypeScript (Deno) servies sous /functions/v1, déploiement depuis le Studio ou la CLI, vérification du jeton, appel de test.',
                'en' => 'Edge Functions: TypeScript (Deno) functions served under /functions/v1, deployed from the Studio or the CLI, token verification, test call.',
                'pt' => 'Edge Functions: funções TypeScript (Deno) servidas em /functions/v1, implementadas a partir do Studio ou da CLI, verificação do token, chamada de teste.',
            ]),
            'icon' => 'code',
            'color' => '#16a34a',
            'route' => self::ROUTE,
            'roles' => $near->roles,
            'disable' => 1,
            'category_id' => $near->category_id,
            'order' => 43,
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
