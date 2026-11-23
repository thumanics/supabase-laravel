<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sidebar entry of Studio > Applications OAuth, in the Accès group after the
 * secrets vault (order 37: the group uses 30 to 36). Nothing is done on a
 * database without menus (fresh install: the seeders create them) or where an
 * entry already exists.
 */
return new class extends Migration
{
    private const SLUG = 'studio-oauth';

    private const ROUTE = '/index/studio/oauth';

    public function up(): void
    {
        if (! Schema::hasTable('menus') || DB::table('menus')->doesntExist()) {
            return;
        }

        $auth = DB::table('menus')->whereIn('slug', ['studio-vault', 'studio-email-templates', 'studio-sms', 'studio-auth'])->orderByDesc('order')->first();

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
                'fr' => 'Applications OAuth : clients autorisés à demander un accès au nom des utilisateurs (assistants MCP, applications tierces).',
                'en' => 'OAuth applications: clients allowed to ask for access on behalf of users (MCP assistants, third-party apps).',
                'pt' => 'Aplicações OAuth: clientes autorizados a pedir acesso em nome dos utilizadores (assistentes MCP, aplicações de terceiros).',
            ]),
            'icon' => 'apps',
            'color' => '#7c3aed',
            'route' => self::ROUTE,
            'roles' => $auth->roles,
            'disable' => 1,
            'category_id' => $auth->category_id,
            'order' => 37,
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
