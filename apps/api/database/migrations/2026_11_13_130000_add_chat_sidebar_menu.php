<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the "chat" entry to the sidebar of an installed database (group
 * Général, after the notifications), for the roles user and admin, so that
 * `php artisan migrate` alone is enough: no re-seed needed.
 *
 * Data only, written with the query builder (no model, hence no model
 * event), and idempotent, like the migration group_sidebar_menus:
 * - an existing `chat` entry is left exactly as the administrator set it;
 * - a custom entry already holding the name or the route keeps it, the
 *   built-in entry is not forced in;
 * - a database with no menu yet, or without the group, is left alone: the
 *   seeders fill it (MenuSeeder lists the same entry).
 *
 * down() removes the entry only if it still is the built-in one.
 */
return new class extends Migration
{
    private const SLUG = 'chat';

    private const ROUTE = '/index/chat';

    private const GROUP = 'Général';

    public function up(): void
    {
        if (! Schema::hasTable('menus') || ! Schema::hasTable('categories') || DB::table('menus')->doesntExist()) {
            return;
        }

        $group = DB::table('categories')->where('name', self::GROUP)->value('id');

        if ($group === null
            || DB::table('menus')->where('slug', self::SLUG)->orWhere('name', self::SLUG)->orWhere('route', self::ROUTE)->exists()) {
            return;
        }

        DB::table('menus')->insert([
            'name' => self::SLUG,
            'slug' => self::SLUG,
            'description' => json_encode([
                'fr' => 'Discutez en temps réel : canaux publics et privés, messages directs, fichiers et mentions.',
                'en' => 'Talk in real time: public and private channels, direct messages, files and mentions.',
                'pt' => 'Converse em tempo real: canais públicos e privados, mensagens diretas, ficheiros e menções.',
            ]),
            'icon' => 'forum',
            'color' => '#4f46e5',
            'route' => self::ROUTE,
            'roles' => json_encode(['user', 'admin']),
            'disable' => 1,
            'category_id' => $group,
            'order' => 4,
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
