<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Menu;
use App\Models\Module;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Contract of the runtime module DEFINITIONS (/api/modules, /api/modules-manifest).
 *
 * These pin the replacement for the deleted "dynamic route" generator: an
 * administrator composes a module, it is stored as data, and the Angular app
 * renders it. Nothing is ever written to disk.
 */
class ModuleManagementTest extends TestCase
{
    use RefreshDatabase;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);

        $this->category = Category::create(['name' => 'Administration', 'order' => 1]);
    }

    /** The factory randomises `is_blocked`; pin every account to a usable state. */
    private function activeUser(): User
    {
        return User::factory()->create([
            'email_verified_at' => now(),
            'otp_enabled' => false,
            'is_blocked' => false,
        ]);
    }

    private function member(): User
    {
        $user = $this->activeUser();
        $user->assignRole('user');

        return $user;
    }

    private function admin(): User
    {
        $user = $this->activeUser();
        $user->assignRole('admin');

        return $user;
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function definition(array $overrides = []): array
    {
        return array_merge([
            'slug' => 'invoices',
            'label' => 'Invoices',
            'label_singular' => 'Invoice',
            'description' => 'Customer invoices',
            'icon' => 'receipt',
            'color' => '#4f46e5',
            'data_source' => 'managed',
            'category_id' => $this->category->id,
            'menu_order' => 5,
            'page_size' => 10,
            'is_enabled' => true,
            'roles' => [],
            'actions' => [
                'create' => true,
                'edit' => true,
                'delete' => true,
                'deleteAll' => false,
                'show' => true,
                'search' => true,
                'export' => false,
            ],
            'fields' => [
                [
                    'key' => 'reference',
                    'label' => 'Reference',
                    'type' => 'text',
                    'required' => true,
                    'unique' => true,
                    'showInTable' => true,
                    'order' => 0,
                ],
                [
                    'key' => 'status',
                    'label' => 'Status',
                    'type' => 'select',
                    'required' => false,
                    'showInTable' => true,
                    'order' => 1,
                    'options' => [
                        ['value' => 'draft', 'label' => 'Draft'],
                        ['value' => 'paid', 'label' => 'Paid'],
                    ],
                ],
            ],
        ], $overrides);
    }

    // ---------------------------------------------------------------- reads --

    public function test_manifest_requires_authentication(): void
    {
        $this->getJson('/api/modules-manifest')->assertStatus(401);
    }

    public function test_a_member_can_read_the_manifest_but_cannot_write_definitions(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);
        $this->postJson('/api/modules', $this->definition())->assertStatus(201);

        Sanctum::actingAs($this->member());

        $manifest = $this->getJson('/api/modules-manifest')->assertOk()->json('data');
        $this->assertCount(1, $manifest);
        $this->assertSame('invoices', $manifest[0]['slug']);

        $this->postJson('/api/modules', $this->definition(['slug' => 'other', 'label' => 'Other']))
            ->assertStatus(403);
        $this->patchJson('/api/modules/invoices', ['label' => 'Hacked'])->assertStatus(403);
        $this->deleteJson('/api/modules/invoices')->assertStatus(403);
    }

    public function test_manifest_is_camel_case_and_hides_modules_the_role_cannot_open(): void
    {
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/modules', $this->definition(['roles' => ['admin']]))->assertStatus(201);
        $this->postJson('/api/modules', $this->definition([
            'slug' => 'tickets',
            'label' => 'Tickets',
            'label_singular' => 'Ticket',
            'roles' => [],
        ]))->assertStatus(201);

        Sanctum::actingAs($this->member());
        $manifest = $this->getJson('/api/modules-manifest')->assertOk()->json('data');

        $this->assertSame(['tickets'], array_column($manifest, 'slug'));
        $this->assertArrayHasKey('labelSingular', $manifest[0]);
        $this->assertArrayHasKey('dataSource', $manifest[0]);
        $this->assertArrayHasKey('pageSize', $manifest[0]);
        $this->assertSame('/index/m/tickets', $manifest[0]['route']);
    }

    public function test_manifest_hides_disabled_modules_even_from_admins(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $this->postJson('/api/modules', $this->definition(['is_enabled' => false]))->assertStatus(201);

        $this->assertSame([], $this->getJson('/api/modules-manifest')->assertOk()->json('data'));
    }

    // --------------------------------------------------------------- writes --

    public function test_an_admin_can_create_a_module(): void
    {
        Sanctum::actingAs($this->admin());

        $response = $this->postJson('/api/modules', $this->definition())->assertStatus(201);

        $this->assertSame('invoices', $response->json('data.slug'));
        $this->assertSame('Invoice', $response->json('data.label_singular'));
        $this->assertCount(2, $response->json('data.fields'));

        $this->assertDatabaseHas('modules', ['slug' => 'invoices', 'is_enabled' => true]);
    }

    public function test_the_slug_is_derived_from_the_label_when_omitted(): void
    {
        Sanctum::actingAs($this->admin());

        $payload = $this->definition(['label' => 'Purchase Orders']);
        unset($payload['slug']);

        $this->postJson('/api/modules', $payload)->assertStatus(201);
        $this->assertDatabaseHas('modules', ['slug' => 'purchase-orders']);
    }

    public function test_camel_case_definition_keys_are_accepted(): void
    {
        Sanctum::actingAs($this->admin());

        $payload = $this->definition();
        $payload['labelSingular'] = 'Invoice';
        $payload['pageSize'] = 25;
        $payload['menuOrder'] = 9;
        $payload['isEnabled'] = true;
        unset($payload['label_singular'], $payload['page_size'], $payload['menu_order'], $payload['is_enabled']);

        $this->postJson('/api/modules', $payload)->assertStatus(201);

        $this->assertDatabaseHas('modules', ['slug' => 'invoices', 'page_size' => 25, 'menu_order' => 9]);
    }

    public function test_reserved_slugs_are_rejected(): void
    {
        Sanctum::actingAs($this->admin());

        // Owned by the shared Angular table, and colliding with core API paths.
        foreach (['users', 'menus', 'documents', 'stores', 'user-jobs', 'modules', 'modules-manifest', 'settings', 'countries'] as $slug) {
            $this->postJson('/api/modules', $this->definition(['slug' => $slug]))
                ->assertStatus(422)
                ->assertJsonValidationErrors(['slug']);
        }

        $this->assertDatabaseCount('modules', 0);
    }

    public function test_a_slug_derived_from_the_label_is_checked_against_the_reserved_list(): void
    {
        Sanctum::actingAs($this->admin());

        $payload = $this->definition(['label' => 'Users']);
        unset($payload['slug']);

        $this->postJson('/api/modules', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['slug']);
    }

    public function test_a_module_cannot_be_renamed_onto_a_reserved_slug(): void
    {
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/modules', $this->definition())->assertStatus(201);

        $this->patchJson('/api/modules/invoices', ['slug' => 'roles'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['slug']);
    }

    // ------------------------------------------------------ schema contract --

    public function test_a_field_key_that_is_not_snake_case_is_rejected(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/modules', $this->definition([
            'fields' => [[
                'key' => 'Not Valid',
                'label' => 'Nope',
                'type' => 'text',
                'required' => false,
                'showInTable' => true,
                'order' => 0,
            ]],
        ]))->assertStatus(422)->assertJsonValidationErrors(['fields.0.key']);
    }

    public function test_an_unknown_field_type_is_rejected(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/modules', $this->definition([
            'fields' => [[
                'key' => 'payload',
                'label' => 'Payload',
                'type' => 'eval',
                'required' => false,
                'showInTable' => true,
                'order' => 0,
            ]],
        ]))->assertStatus(422)->assertJsonValidationErrors(['fields.0.type']);
    }

    public function test_a_select_field_without_options_is_rejected(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/modules', $this->definition([
            'fields' => [[
                'key' => 'status',
                'label' => 'Status',
                'type' => 'select',
                'required' => true,
                'showInTable' => true,
                'order' => 0,
            ]],
        ]))->assertStatus(422)->assertJsonValidationErrors(['fields.0.options']);
    }

    public function test_options_on_a_non_option_field_are_rejected(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/modules', $this->definition([
            'fields' => [[
                'key' => 'title',
                'label' => 'Title',
                'type' => 'text',
                'required' => true,
                'showInTable' => true,
                'order' => 0,
                'options' => [['value' => 'a', 'label' => 'A']],
            ]],
        ]))->assertStatus(422)->assertJsonValidationErrors(['fields.0.options']);
    }

    public function test_a_duplicate_field_key_is_rejected(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/modules', $this->definition([
            'fields' => [
                ['key' => 'title', 'label' => 'Title', 'type' => 'text', 'required' => true, 'showInTable' => true, 'order' => 0],
                ['key' => 'title', 'label' => 'Title again', 'type' => 'text', 'required' => false, 'showInTable' => false, 'order' => 1],
            ],
        ]))->assertStatus(422)->assertJsonValidationErrors(['fields.1.key']);
    }

    public function test_a_reserved_field_key_is_rejected(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/modules', $this->definition([
            'fields' => [
                ['key' => 'created_by', 'label' => 'Owner', 'type' => 'text', 'required' => false, 'showInTable' => true, 'order' => 0],
            ],
        ]))->assertStatus(422)->assertJsonValidationErrors(['fields.0.key']);
    }

    public function test_a_resource_backed_module_must_use_an_allow_listed_resource(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/modules', $this->definition([
            'slug' => 'shell',
            'data_source' => 'resource',
            'resource' => 'artisan-exec',
        ]))->assertStatus(422)->assertJsonValidationErrors(['resource']);

        $this->postJson('/api/modules', $this->definition([
            'slug' => 'people',
            'label' => 'People',
            'data_source' => 'resource',
            'resource' => 'users',
        ]))->assertStatus(201);
    }

    // ------------------------------------------------------------ menu sync --

    public function test_creating_a_module_creates_its_menu_row(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/modules', $this->definition(['roles' => ['admin']]))->assertStatus(201);

        $menu = Menu::where('slug', 'invoices')->first();

        $this->assertNotNull($menu);
        $this->assertSame('/index/m/invoices', $menu->route);
        $this->assertSame('receipt', $menu->icon);
        $this->assertSame(['admin'], $menu->roles);
        $this->assertSame($this->category->id, $menu->category_id);
        $this->assertSame(5, $menu->order);
        // `menus.disable` is inverted: 1 means the entry is ACTIVE/visible
        // (see the 2025_08_29 migration and MenuSeeder).
        $this->assertSame(1, $menu->disable);
        $this->assertSame('Customer invoices', $menu->getDescriptionForLocale('fr'));
    }

    public function test_a_module_without_explicit_roles_gets_a_menu_open_to_every_role(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/modules', $this->definition(['roles' => []]))->assertStatus(201);

        $menu = Menu::where('slug', 'invoices')->firstOrFail();

        $this->assertEqualsCanonicalizing(['admin', 'user'], $menu->roles);
    }

    public function test_disabling_a_module_removes_its_menu_row(): void
    {
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/modules', $this->definition())->assertStatus(201);
        $this->assertDatabaseHas('menus', ['slug' => 'invoices']);

        $this->patchJson('/api/modules/invoices', ['is_enabled' => false])->assertSuccessful();

        $this->assertDatabaseMissing('menus', ['slug' => 'invoices']);
    }

    public function test_deleting_a_module_removes_its_menu_row(): void
    {
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/modules', $this->definition())->assertStatus(201);

        $this->deleteJson('/api/modules/invoices')->assertSuccessful();

        $this->assertDatabaseMissing('menus', ['slug' => 'invoices']);
        $this->assertNotNull(Module::withTrashed()->where('slug', 'invoices')->first()->deleted_at);
    }

    public function test_updating_a_module_updates_its_menu_row(): void
    {
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/modules', $this->definition())->assertStatus(201);

        $this->patchJson('/api/modules/invoices', ['icon' => 'payments', 'menu_order' => 42])->assertSuccessful();

        $menu = Menu::where('slug', 'invoices')->firstOrFail();
        $this->assertSame('payments', $menu->icon);
        $this->assertSame(42, $menu->order);
    }
}
