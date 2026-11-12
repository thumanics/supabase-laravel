<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Module;
use App\Models\ModuleRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Contract of the module DATA endpoints (/api/modules/{slug}/records...).
 *
 * The paths and response envelopes here are consumed verbatim by the Angular
 * GenericApiService, so the assertions double as the API specification.
 */
class ModuleRecordsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'api']);

        Category::create(['name' => 'Administration', 'order' => 1]);
    }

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
     */
    private function module(array $overrides = []): Module
    {
        return Module::create(array_merge([
            'slug' => 'invoices',
            'label' => 'Invoices',
            'label_singular' => 'Invoice',
            'icon' => 'receipt',
            'color' => '#4f46e5',
            'data_source' => 'managed',
            'roles' => [],
            'menu_order' => 1,
            'page_size' => 10,
            'is_enabled' => true,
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
                [
                    'key' => 'amount',
                    'label' => 'Amount',
                    'type' => 'number',
                    'required' => false,
                    'showInTable' => true,
                    'order' => 2,
                    'min' => 0,
                    'max' => 10000,
                ],
            ],
        ], $overrides));
    }

    // ----------------------------------------------------------------- CRUD --

    public function test_records_require_authentication(): void
    {
        $this->module();

        $this->getJson('/api/modules/invoices/records')->assertStatus(401);
    }

    public function test_a_record_can_be_created_listed_updated_and_deleted(): void
    {
        $this->module();
        $user = $this->member();
        Sanctum::actingAs($user);

        $created = $this->postJson('/api/modules/invoices/records', [
            'reference' => 'INV-001',
            'status' => 'draft',
            'amount' => 120.5,
        ])->assertStatus(201);

        $created->assertJsonPath('data.data.reference', 'INV-001');
        $created->assertJsonPath('data.data.status', 'draft');
        $created->assertJsonStructure(['data' => ['id', 'data', 'created_at', 'updated_at'], 'message']);

        $id = $created->json('data.id');
        $this->assertSame($user->id, ModuleRecord::find($id)->created_by);

        $list = $this->getJson('/api/modules/invoices/records')->assertOk();
        $list->assertJsonStructure([
            'data' => [['id', 'data', 'created_at', 'updated_at']],
            'meta' => ['current_page', 'per_page', 'total'],
        ]);
        $this->assertSame(1, $list->json('meta.total'));
        $this->assertSame(10, $list->json('meta.per_page'));

        $this->getJson("/api/modules/invoices/records/{$id}")
            ->assertOk()
            ->assertJsonPath('data.data.reference', 'INV-001');

        // PATCH is a partial update: the untouched keys survive.
        $this->patchJson("/api/modules/invoices/records/{$id}", ['status' => 'paid'])
            ->assertOk()
            ->assertJsonPath('data.data.status', 'paid')
            ->assertJsonPath('data.data.reference', 'INV-001');

        $this->deleteJson("/api/modules/invoices/records/{$id}")->assertOk();

        $this->assertSame(0, $this->getJson('/api/modules/invoices/records')->json('meta.total'));
        $this->assertSoftDeleted('module_records', ['id' => $id]);
    }

    public function test_only_its_author_or_an_administrator_changes_a_record(): void
    {
        $this->module();
        Sanctum::actingAs($this->member());
        $id = $this->postJson('/api/modules/invoices/records', ['reference' => 'INV-OWN'])->assertStatus(201)->json('data.id');

        Sanctum::actingAs($this->member());
        $this->putJson("/api/modules/invoices/records/{$id}", ['reference' => 'INV-STOLEN'])->assertStatus(403);
        $this->deleteJson("/api/modules/invoices/records/{$id}")->assertStatus(403);
        $this->getJson("/api/modules/invoices/records/{$id}")->assertOk();

        Sanctum::actingAs($this->admin());
        $this->deleteJson("/api/modules/invoices/records/{$id}")->assertOk();
    }

    public function test_a_record_payload_may_be_wrapped_in_a_data_key(): void
    {
        $this->module();
        Sanctum::actingAs($this->member());

        $this->postJson('/api/modules/invoices/records', ['data' => ['reference' => 'INV-009']])
            ->assertStatus(201)
            ->assertJsonPath('data.data.reference', 'INV-009');
    }

    public function test_undeclared_keys_are_dropped_instead_of_being_persisted(): void
    {
        $this->module();
        Sanctum::actingAs($this->member());

        $response = $this->postJson('/api/modules/invoices/records', [
            'reference' => 'INV-002',
            'created_by' => 999,
            'is_admin' => true,
        ])->assertStatus(201);

        $this->assertSame(['reference' => 'INV-002'], $response->json('data.data'));
    }

    // ----------------------------------------------------- schema contract --

    public function test_a_missing_required_field_is_rejected(): void
    {
        $this->module();
        Sanctum::actingAs($this->member());

        $this->postJson('/api/modules/invoices/records', ['status' => 'draft'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reference']);
    }

    public function test_a_value_outside_the_select_options_is_rejected(): void
    {
        $this->module();
        Sanctum::actingAs($this->member());

        $this->postJson('/api/modules/invoices/records', ['reference' => 'INV-003', 'status' => 'exploded'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['status']);
    }

    public function test_a_number_outside_its_bounds_is_rejected(): void
    {
        $this->module();
        Sanctum::actingAs($this->member());

        $this->postJson('/api/modules/invoices/records', ['reference' => 'INV-004', 'amount' => 99999])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['amount']);
    }

    public function test_a_duplicate_value_on_a_unique_field_is_rejected(): void
    {
        $this->module();
        Sanctum::actingAs($this->member());

        $this->postJson('/api/modules/invoices/records', ['reference' => 'INV-005'])->assertStatus(201);

        $this->postJson('/api/modules/invoices/records', ['reference' => 'INV-005'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reference']);
    }

    public function test_a_unique_field_can_be_updated_on_its_own_record(): void
    {
        $this->module();
        Sanctum::actingAs($this->member());

        $id = $this->postJson('/api/modules/invoices/records', ['reference' => 'INV-006'])->json('data.id');

        $this->patchJson("/api/modules/invoices/records/{$id}", ['reference' => 'INV-006', 'status' => 'paid'])
            ->assertOk();
    }

    // --------------------------------------------------------- list, search --

    public function test_search_filters_on_declared_json_keys_and_ignores_the_others(): void
    {
        $module = $this->module();
        Sanctum::actingAs($this->member());

        foreach ([['ACME-1', 'draft'], ['ACME-2', 'paid'], ['GLOBEX-1', 'paid']] as [$reference, $status]) {
            ModuleRecord::create([
                'module_id' => $module->id,
                'data' => ['reference' => $reference, 'status' => $status],
            ]);
        }

        $byTerm = $this->postJson('/api/modules/invoices/records/search', [
            'search' => ['value' => 'ACME'],
        ])->assertOk();
        $this->assertSame(2, $byTerm->json('meta.total'));

        $byFilter = $this->postJson('/api/modules/invoices/records/search', [
            'filters' => [['field' => 'status', 'operator' => '=', 'value' => 'paid']],
        ])->assertOk();
        $this->assertSame(2, $byFilter->json('meta.total'));

        // An undeclared field must be ignored, never interpolated into the query.
        $ignored = $this->postJson('/api/modules/invoices/records/search', [
            'filters' => [['field' => 'id) or 1=1 --', 'operator' => '=', 'value' => 'x']],
        ])->assertOk();
        $this->assertSame(3, $ignored->json('meta.total'));
    }

    public function test_pagination_and_sorting_use_the_declared_keys(): void
    {
        $module = $this->module();
        Sanctum::actingAs($this->member());

        foreach (['C', 'A', 'B'] as $reference) {
            ModuleRecord::create(['module_id' => $module->id, 'data' => ['reference' => $reference]]);
        }

        $page = $this->getJson('/api/modules/invoices/records?per_page=2&page=2&sort=reference&direction=asc')
            ->assertOk();

        $this->assertSame(2, $page->json('meta.current_page'));
        $this->assertSame(2, $page->json('meta.per_page'));
        $this->assertSame(3, $page->json('meta.total'));
        $this->assertSame('C', $page->json('data.0.data.reference'));

        // `limit` is the alias the Angular client sends.
        $this->assertSame(1, $this->getJson('/api/modules/invoices/records?limit=1')->json('meta.per_page'));
    }

    /**
     * The shared Angular list reads `response.pagination`, other screens read
     * `response.meta`. Both must be present and identical on every list-shaped
     * response.
     */
    public function test_list_and_search_expose_the_pagination_envelope_under_both_keys(): void
    {
        $module = $this->module();
        Sanctum::actingAs($this->member());

        ModuleRecord::create(['module_id' => $module->id, 'data' => ['reference' => 'INV-100']]);

        foreach ([
            $this->getJson('/api/modules/invoices/records'),
            $this->postJson('/api/modules/invoices/records/search', []),
        ] as $response) {
            $response->assertOk()->assertJsonStructure([
                'data',
                'meta' => ['current_page', 'per_page', 'total'],
                'pagination' => ['current_page', 'per_page', 'total'],
            ]);

            $this->assertSame($response->json('meta'), $response->json('pagination'));
            $this->assertSame(1, $response->json('pagination.total'));
        }
    }

    // ----------------------------------------------------------- the guards --

    public function test_a_role_that_is_not_allowed_gets_403(): void
    {
        $this->module(['roles' => ['admin']]);
        Sanctum::actingAs($this->member());

        $this->getJson('/api/modules/invoices/records')->assertStatus(403);
        $this->postJson('/api/modules/invoices/records', ['reference' => 'X'])->assertStatus(403);
        $this->postJson('/api/modules/invoices/records/search', [])->assertStatus(403);
    }

    public function test_an_admin_bypasses_the_role_restriction(): void
    {
        $this->module(['roles' => ['user']]);
        Sanctum::actingAs($this->admin());

        $this->getJson('/api/modules/invoices/records')->assertOk();
    }

    public function test_a_disabled_module_is_closed_to_everyone_including_admins(): void
    {
        $this->module(['is_enabled' => false]);

        Sanctum::actingAs($this->member());
        $this->getJson('/api/modules/invoices/records')->assertStatus(404);

        Sanctum::actingAs($this->admin());
        $this->getJson('/api/modules/invoices/records')->assertStatus(404);
        $this->postJson('/api/modules/invoices/records', ['reference' => 'X'])->assertStatus(404);
    }

    public function test_a_disabled_action_is_refused(): void
    {
        $this->module(['actions' => ['create' => false, 'edit' => false, 'delete' => false]]);
        Sanctum::actingAs($this->admin());

        $this->getJson('/api/modules/invoices/records')->assertOk();
        $this->postJson('/api/modules/invoices/records', ['reference' => 'X'])->assertStatus(403);
    }

    public function test_a_resource_backed_module_refuses_the_record_endpoints(): void
    {
        $this->module([
            'slug' => 'people',
            'label' => 'People',
            'label_singular' => 'Person',
            'data_source' => 'resource',
            'resource' => 'users',
        ]);
        Sanctum::actingAs($this->admin());

        $this->getJson('/api/modules/people/records')->assertStatus(400);
        $this->postJson('/api/modules/people/records', ['reference' => 'X'])->assertStatus(400);
        $this->postJson('/api/modules/people/records/search', [])->assertStatus(400);
    }
}
