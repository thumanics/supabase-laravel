<?php

declare(strict_types=1);

namespace Tests\Feature\Chat;

use Database\Seeders\CategorySeeder;
use Database\Seeders\MenuSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The data migration `add_chat_sidebar_menu` adds the chat entry to the
 * sidebar of an installed database, without a re-seed.
 */
class ChatSidebarMenuMigrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_database_without_menus_is_left_to_the_seeders(): void
    {
        $this->migration()->up();

        $this->assertSame(0, DB::table('menus')->count());
    }

    public function test_the_seeders_list_the_chat_for_users_and_administrators(): void
    {
        $this->seed([CategorySeeder::class, MenuSeeder::class]);

        $chat = DB::table('menus')->where('slug', 'chat')->first();

        $this->assertNotNull($chat);
        $this->assertSame('/index/chat', $chat->route);
        $this->assertEqualsCanonicalizing(['user', 'admin'], json_decode((string) $chat->roles, true));
    }

    public function test_it_adds_the_entry_to_an_installed_sidebar_once(): void
    {
        $this->seed([CategorySeeder::class, MenuSeeder::class]);
        DB::table('menus')->where('slug', 'chat')->delete();
        $count = DB::table('menus')->count();

        $this->migration()->up();
        $this->migration()->up();

        $chat = DB::table('menus')->where('slug', 'chat')->first();
        $this->assertSame($count + 1, DB::table('menus')->count());
        $this->assertSame('/index/chat', $chat->route);
        $this->assertSame('forum', $chat->icon);
        $this->assertEqualsCanonicalizing(['user', 'admin'], json_decode((string) $chat->roles, true));
        $this->assertSame(
            DB::table('categories')->where('name', 'Général')->value('id'),
            $chat->category_id,
        );
        $this->assertSame(['fr', 'en', 'pt'], array_keys(json_decode((string) $chat->description, true)));
    }

    public function test_an_entry_the_administrator_changed_is_left_alone_and_down_removes_the_built_in_one(): void
    {
        $this->seed([CategorySeeder::class, MenuSeeder::class]);
        DB::table('menus')->where('slug', 'chat')->update(['icon' => 'chat_bubble', 'roles' => json_encode(['admin'])]);

        $this->migration()->up();

        $chat = DB::table('menus')->where('slug', 'chat')->first();
        $this->assertSame('chat_bubble', $chat->icon);
        $this->assertSame(['admin'], json_decode((string) $chat->roles, true));

        $this->migration()->down();
        $this->assertSame(0, DB::table('menus')->where('slug', 'chat')->count());
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_13_130000_add_chat_sidebar_menu.php');
    }
}
