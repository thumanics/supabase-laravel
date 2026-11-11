<?php

namespace Tests\Feature\Modules;

use App\Models\Category;
use App\Models\Menu;
use App\Models\Module;
use App\Services\Modules\ModuleMenuSynchronizer;
use Database\Seeders\CategorySeeder;
use Database\Seeders\MenuSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * MenuSeeder upserts the built-in entries by slug: re-seeding must neither
 * duplicate them nor wipe the entries the runtime modules added.
 */
class MenuSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_reseeding_keeps_module_menus_and_restores_the_built_in_entries(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
        // The groups alone, without CategorySeeder renaming the former ones:
        // MenuSeeder only needs them to exist.
        foreach (array_keys(CategorySeeder::GROUPS) as $order => $name) {
            Category::create(['name' => $name, 'order' => $order + 1]);
        }

        $this->seed(MenuSeeder::class);
        $builtIn = Menu::query()->count();

        $module = Module::create([
            'slug' => 'invoices',
            'label' => 'Invoices',
            'label_singular' => 'Invoice',
            'fields' => [['key' => 'reference', 'label' => 'Reference', 'type' => 'text', 'order' => 0]],
        ]);
        app(ModuleMenuSynchronizer::class)->sync($module);

        $home = Menu::query()->where('slug', 'home')->firstOrFail();
        $home->update(['icon' => 'changed']);

        $this->seed(MenuSeeder::class);

        $this->assertSame($builtIn + 1, Menu::query()->count());
        $this->assertTrue(Menu::query()->where('slug', 'invoices')->where('route', '/index/m/invoices')->exists());
        $this->assertSame($home->id, Menu::query()->where('slug', 'home')->value('id'));
        $this->assertSame('home', Menu::query()->where('slug', 'home')->value('icon'));
        $this->assertSame(['user', 'admin'], Menu::query()->where('slug', 'home')->first()->roles);
    }

    public function test_reseeding_renames_the_former_groups_and_splits_the_operations_entry(): void
    {
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);
        foreach (array_keys(CategorySeeder::RENAMED) as $order => $name) {
            Category::create(['name' => $name, 'order' => $order + 1]);
        }
        $administration = Category::query()->where('name', 'Administration')->firstOrFail();
        $moduleMenu = Menu::create(['name' => 'invoices', 'slug' => 'invoices', 'icon' => 'list', 'color' => '#000000', 'route' => '/index/m/invoices', 'roles' => ['admin'], 'category_id' => $administration->id, 'order' => 50]);
        Menu::create(['name' => 'studio-ops', 'slug' => 'studio-ops', 'icon' => 'tune', 'color' => '#7c3aed', 'route' => '/index/studio/ops', 'roles' => ['admin'], 'category_id' => $administration->id, 'order' => 16]);

        $this->seed([CategorySeeder::class, MenuSeeder::class]);
        $this->seed([CategorySeeder::class, MenuSeeder::class]);

        $this->assertSame(
            array_keys(CategorySeeder::GROUPS),
            Category::query()->orderBy('order')->pluck('name')->all(),
        );
        $this->assertSame('Exploitation', $administration->refresh()->name);
        $this->assertSame($administration->id, $moduleMenu->refresh()->category_id);
        $this->assertFalse(Menu::query()->where('slug', 'studio-ops')->exists());

        $grouped = Menu::query()->with('category')->orderBy('order')->get()
            ->groupBy(fn (Menu $menu): string => $menu->category->name)
            ->map(fn ($menus): array => $menus->pluck('slug')->all());

        $this->assertSame(['studio-tables', 'studio-storage', 'studio-vector'], $grouped['Données']);
        $this->assertSame(['users', 'roles', 'permissions', 'studio-auth'], $grouped['Accès']);
        $this->assertSame(['studio-realtime', 'studio-cron', 'studio-webhooks'], $grouped['Automatisation']);
        $this->assertSame('/index/studio/ops/auth-settings', Menu::query()->where('slug', 'studio-auth')->value('route'));
    }

    public function test_reseeding_keeps_what_an_administrator_changed_on_a_group(): void
    {
        // A custom group already holds the slug a built-in one would take.
        Category::create(['name' => 'Mes données', 'slug' => 'donnees', 'order' => 9]);

        $this->seed(CategorySeeder::class);

        $data = Category::query()->where('name', 'Données')->firstOrFail();
        $this->assertSame('donnees-2', $data->slug);

        $access = Category::query()->where('name', 'Accès')->firstOrFail();
        $access->update(['order' => 42, 'icon' => 'lock', 'navigation_type' => 'dropdown']);

        $this->seed(CategorySeeder::class);

        $access->refresh();
        $this->assertSame(42, $access->order);
        $this->assertSame('lock', $access->icon);
        $this->assertSame('dropdown', $access->navigation_type);
        $this->assertSame(1, Category::query()->where('name', 'Accès')->count());
        $this->assertSame('donnees-2', $data->refresh()->slug);
    }
}
