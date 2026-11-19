<?php

declare(strict_types=1);

namespace Tests\Feature\Modules;

use App\Models\Category;
use App\Models\Menu;
use Database\Seeders\CategorySeeder;
use Database\Seeders\MenuSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The data migration `group_sidebar_menus` sorts the sidebar of an installed
 * database into the five groups of the studio layout, without a re-seed.
 */
class GroupSidebarMenusMigrationTest extends TestCase
{
    use RefreshDatabase;

    private const GROUPS = ['Général', 'Données', 'Accès', 'Automatisation', 'Exploitation'];

    /** The built-in entries the former sidebar lacked. */
    private const CREATED = ['studio-auth', 'studio-realtime', 'studio-vector', 'studio-backups', 'studio-cron', 'studio-webhooks', 'studio-logs', 'studio-jobs'];

    public function test_a_fresh_database_is_left_to_the_seeders(): void
    {
        $this->migration()->up();

        $this->assertSame(0, Category::query()->count());
        $this->assertSame(0, Menu::query()->count());
    }

    public function test_it_sorts_an_installed_sidebar_into_the_five_groups(): void
    {
        [$administration, $custom] = $this->installFormerSidebar();

        $this->migration()->up();

        $this->assertSame(self::GROUPS, Category::query()->orderBy('order')->pluck('name')->all());
        $this->assertSame('Exploitation', $administration->refresh()->name);
        $this->assertSame(
            ['general', 'donnees', 'acces', 'automatisation', 'exploitation'],
            Category::query()->orderBy('order')->pluck('slug')->all(),
        );

        $this->assertSame([
            'Général' => ['home', 'analytics', 'notifications', 'settings'],
            'Données' => ['studio-tables', 'studio-storage', 'studio-vector'],
            'Accès' => ['users', 'roles', 'permissions', 'studio-auth'],
            'Automatisation' => ['studio-realtime', 'studio-cron', 'studio-webhooks'],
            'Exploitation' => ['studio-logs', 'studio-jobs', 'studio-backups', 'logs', 'managemenu', 'categories', 'invoices'],
        ], $this->sidebar());

        $this->assertFalse(Menu::query()->where('slug', 'studio-ops')->exists());

        $routes = Menu::query()->pluck('route', 'slug');
        $this->assertSame('/index/studio/ops/auth-settings', $routes['studio-auth']);
        $this->assertSame('/index/studio/realtime', $routes['studio-realtime']);
        $this->assertSame('/index/studio/vector', $routes['studio-vector']);
        $this->assertSame('/index/studio/backups', $routes['studio-backups']);
        $this->assertSame('/index/studio/ops/cron', $routes['studio-cron']);
        $this->assertSame('/index/studio/ops/webhooks', $routes['studio-webhooks']);
        $this->assertSame('/index/studio/ops/logs', $routes['studio-logs']);
        $this->assertSame('/index/studio/ops/jobs', $routes['studio-jobs']);

        foreach (self::CREATED as $slug) {
            $created = Menu::query()->where('slug', $slug)->firstOrFail();
            $this->assertSame(['admin'], $created->roles, $slug);
            $this->assertSame(['fr', 'en', 'pt'], array_keys($created->description), $slug);
        }

        // The custom entry: same group (renamed in place), same everything.
        $after = $custom->fresh();
        $this->assertSame($custom->getAttributes(), $after->getAttributes());
        $this->assertSame(['editor'], $after->roles);
    }

    public function test_it_keeps_what_an_administrator_changed_on_a_built_in_entry(): void
    {
        $this->installFormerSidebar();
        Menu::query()->where('slug', 'users')->update(['icon' => 'group', 'color' => '#111111', 'roles' => json_encode(['admin', 'manager'])]);

        $this->migration()->up();

        $users = Menu::query()->where('slug', 'users')->firstOrFail();
        $this->assertSame('Accès', $users->category->name);
        $this->assertSame('group', $users->icon);
        $this->assertSame('#111111', $users->color);
        $this->assertSame(['admin', 'manager'], $users->roles);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->installFormerSidebar();

        $this->migration()->up();
        $categories = DB::table('categories')->orderBy('id')->get(['id', 'name', 'slug', 'order', 'icon', 'position_reference_id'])->toArray();
        $menus = DB::table('menus')->orderBy('id')->get(['id', 'slug', 'route', 'category_id', 'order', 'roles'])->toArray();

        $this->migration()->up();

        $this->assertEquals($categories, DB::table('categories')->orderBy('id')->get(['id', 'name', 'slug', 'order', 'icon', 'position_reference_id'])->toArray());
        $this->assertEquals($menus, DB::table('menus')->orderBy('id')->get(['id', 'slug', 'route', 'category_id', 'order', 'roles'])->toArray());
    }

    public function test_it_gives_the_sidebar_the_seeders_give(): void
    {
        $this->installFormerSidebar();
        $this->migration()->up();
        // The entries added since by their own data migrations (chat, each
        // studio screen, the sync centre), then the order normalisation: an
        // installed database ends with the sidebar of a fresh seed.
        $later = glob(database_path('migrations/2026_11_*_add_*menu*.php')) ?: [];
        sort($later);
        foreach ($later as $file) {
            (require $file)->up();
        }
        (require database_path('migrations/2026_11_19_200000_normalize_sidebar_menu_order.php'))->up();
        $migrated = $this->sidebar();
        $created = fn (): array => DB::table('menus')->whereIn('slug', self::CREATED)->orderBy('slug')
            ->get(['slug', 'name', 'icon', 'color', 'route', 'roles', 'description', 'order', 'disable'])
            ->map(fn (object $row): array => [
                ...(array) $row,
                'roles' => json_decode($row->roles, true),
                'description' => json_decode($row->description, true),
            ])->all();
        $createdByMigration = $created();
        $this->assertCount(count(self::CREATED), $createdByMigration);

        $this->seed([CategorySeeder::class, MenuSeeder::class]);

        // Same groups and positions for every entry, same values for the
        // entries the migration had to create.
        $this->assertSame($migrated, $this->sidebar());
        $this->assertSame($createdByMigration, $created());
    }

    public function test_a_custom_entry_holding_a_built_in_route_is_not_overwritten(): void
    {
        [$administration] = $this->installFormerSidebar();
        $custom = $this->menu('my-webhooks', '/index/studio/ops/webhooks', $administration->id, 70, ['editor']);

        $this->migration()->up();

        $this->assertFalse(Menu::query()->where('slug', 'studio-webhooks')->exists());
        $this->assertSame($custom->getAttributes(), $custom->fresh()->getAttributes());
    }

    public function test_a_built_in_entry_without_slug_is_matched_by_name_then_route(): void
    {
        $this->installFormerSidebar();
        DB::table('menus')->where('slug', 'users')->update(['slug' => null]);
        DB::table('menus')->where('slug', 'roles')->update(['slug' => null, 'name' => 'Rôles']);
        $count = DB::table('menus')->count();

        $this->migration()->up();

        $users = Menu::query()->where('slug', 'users')->firstOrFail();
        $this->assertSame('Accès', $users->category->name);
        $this->assertSame(20, $users->order);

        $roles = Menu::query()->where('slug', 'roles')->firstOrFail();
        $this->assertSame('Rôles', $roles->name);
        $this->assertSame('/index/role', $roles->route);
        $this->assertSame('Accès', $roles->category->name);

        // studio-ops retired, the eight missing entries created, no duplicate.
        $this->assertSame($count - 1 + count(self::CREATED), DB::table('menus')->count());
    }

    public function test_a_former_group_whose_new_name_already_exists_is_merged_into_it(): void
    {
        [$administration, $custom] = $this->installFormerSidebar();
        $general = Category::create(['name' => 'Général', 'slug' => 'general', 'order' => 7]);
        $exploitation = Category::create(['name' => 'Exploitation', 'slug' => 'exploitation', 'order' => 8]);
        $extra = $this->menu('reports', '/index/m/reports', (int) Category::query()->where('name', 'Dashboard')->value('id'), 60);

        $this->migration()->up();

        $this->assertEqualsCanonicalizing(self::GROUPS, Category::query()->pluck('name')->all());
        $this->assertFalse(Category::query()->whereKey($administration->id)->exists());
        $this->assertSame($exploitation->id, $custom->fresh()->category_id);
        $this->assertSame($general->id, $extra->fresh()->category_id);
        $this->assertSame($general->id, Menu::query()->where('slug', 'home')->value('category_id'));
        $this->assertSame(1, Menu::query()->where('slug', 'home')->count());

        $names = Category::query()->pluck('name')->all();
        $this->migration()->up();
        $this->assertSame($names, Category::query()->pluck('name')->all());
    }

    public function test_down_restores_the_three_former_groups(): void
    {
        [$administration, $custom] = $this->installFormerSidebar();

        $this->migration()->up();
        $this->migration()->down();

        $this->assertEqualsCanonicalizing(['Dashboard', 'Autorisation', 'Administration'], Category::query()->pluck('name')->all());
        $this->assertSame($administration->id, Menu::query()->where('slug', 'studio-tables')->value('category_id'));
        $this->assertSame($administration->id, $custom->fresh()->category_id);
    }

    /**
     * The sidebar as the former seeders left it, plus one custom entry.
     *
     * @return array{Category, Menu}
     */
    private function installFormerSidebar(): array
    {
        $dashboard = Category::create(['name' => 'Dashboard', 'slug' => 'dashboard', 'order' => 1]);
        $authorisation = Category::create(['name' => 'Autorisation', 'slug' => 'autorisation', 'order' => 2]);
        $administration = Category::create(['name' => 'Administration', 'slug' => 'administration', 'order' => 3]);

        $this->menu('home', '/index', $dashboard->id, 1, ['user', 'admin']);
        $this->menu('analytics', '/index/dashboard', $dashboard->id, 2);
        $this->menu('notifications', '/index/notifications/all', $dashboard->id, 3, ['user', 'admin']);
        $this->menu('settings', '/index/settings', $dashboard->id, 9, ['user', 'admin']);
        $this->menu('logs', '/index/log', $administration->id, 10);
        $this->menu('users', '/index/users', $administration->id, 11);
        $this->menu('managemenu', '/index/managemenu', $administration->id, 12);
        $this->menu('categories', '/index/category', $administration->id, 13);
        $this->menu('studio-tables', '/index/studio/tables', $administration->id, 21);
        $this->menu('studio-storage', '/index/studio/storage', $administration->id, 15);
        $this->menu('studio-ops', '/index/studio/ops', $administration->id, 16);
        $this->menu('roles', '/index/role', $authorisation->id, 17);
        $this->menu('permissions', '/index/permission', $authorisation->id, 18);

        $custom = $this->menu('invoices', '/index/m/invoices', $administration->id, 50, ['editor']);

        return [$administration, $custom];
    }

    /** @param  list<string>  $roles */
    private function menu(string $slug, string $route, int $categoryId, int $order, array $roles = ['admin']): Menu
    {
        $id = DB::table('menus')->insertGetId([
            'name' => $slug,
            'slug' => $slug,
            'icon' => 'list',
            'color' => '#000000',
            'route' => $route,
            'roles' => json_encode($roles),
            'category_id' => $categoryId,
            'order' => $order,
            'disable' => 1,
            'created_at' => '2026-01-01 00:00:00',
            'updated_at' => '2026-01-01 00:00:00',
        ]);

        return Menu::query()->findOrFail($id);
    }

    /** @return array<string, list<string>> group name => slugs, in display order */
    private function sidebar(): array
    {
        return Category::query()->orderBy('order')->get()
            ->mapWithKeys(fn (Category $category): array => [
                // Ties (an administrator's entry at a built-in order) by id: stable across databases.
                $category->name => Menu::query()->where('category_id', $category->id)->orderBy('order')->orderBy('id')->pluck('slug')->all(),
            ])->all();
    }

    private function migration(): Migration
    {
        return require database_path('migrations/2026_11_11_100000_group_sidebar_menus.php');
    }
}
