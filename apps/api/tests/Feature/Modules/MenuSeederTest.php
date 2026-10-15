<?php

namespace Tests\Feature\Modules;

use App\Models\Category;
use App\Models\Menu;
use App\Models\Module;
use App\Services\Modules\ModuleMenuSynchronizer;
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
        // Not CategorySeeder: it hard-codes position_reference_id = 1, which
        // only holds on a freshly created sequence.
        foreach (['Dashboard', 'Administration', 'Autorisation'] as $order => $name) {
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
}
