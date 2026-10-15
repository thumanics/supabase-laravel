<?php

namespace Tests\Feature\Modules;

use App\Models\Category;
use App\Models\Module;
use App\Models\ModuleRecord;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The module engine stores definitions and records as jsonb and queries the
 * record documents with jsonb operators served by a GIN index.
 */
class ModuleJsonbTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Role::firstOrCreate(['name' => 'user', 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => 'manager', 'guard_name' => 'api']);
        Category::create(['name' => 'Administration', 'order' => 1]);
    }

    public function test_module_json_columns_are_jsonb(): void
    {
        $types = collect(DB::select(
            "select table_name, column_name, data_type from information_schema.columns
             where table_schema = current_schema()
               and (table_name, column_name) in (('modules', 'fields'), ('modules', 'actions'), ('modules', 'roles'), ('module_records', 'data'))"
        ))->mapWithKeys(fn (object $row) => ["{$row->table_name}.{$row->column_name}" => $row->data_type]);

        $this->assertEquals([
            'module_records.data' => 'jsonb',
            'modules.actions' => 'jsonb',
            'modules.fields' => 'jsonb',
            'modules.roles' => 'jsonb',
        ], $types->sortKeys()->all());
    }

    public function test_record_documents_have_a_gin_index(): void
    {
        $definition = DB::table('pg_indexes')
            ->where('tablename', 'module_records')
            ->where('indexname', 'module_records_data_gin')
            ->value('indexdef');

        $this->assertNotNull($definition);
        $this->assertStringContainsString('USING gin', $definition);
        $this->assertStringContainsString('jsonb_path_ops', $definition);
    }

    public function test_equality_and_membership_filters_are_served_by_the_gin_index(): void
    {
        $module = $this->module();
        $this->records($module);

        DB::statement('SET LOCAL enable_seqscan = off');

        foreach ([
            ModuleRecord::query()->whereDataEquals('status', 'paid'),
            ModuleRecord::query()->whereDataIn('status', ['draft', 'paid']),
            ModuleRecord::query()->whereDataHas('tags', ['urgent']),
        ] as $query) {
            $plan = collect($query->explain())->pluck('QUERY PLAN')->implode("\n");

            $this->assertStringContainsString('module_records_data_gin', $plan, $plan);
        }
    }

    public function test_equality_matches_the_stored_json_type_from_a_text_filter(): void
    {
        $module = $this->module();
        $this->records($module);
        Sanctum::actingAs($this->member());

        $this->assertSame(['B'], $this->search([['field' => 'amount', 'operator' => '=', 'value' => '10']]));
        $this->assertSame(['B'], $this->search([['field' => 'amount', 'operator' => 'eq', 'value' => 10]]));
        $this->assertSame(['A', 'C'], $this->search([['field' => 'status', 'operator' => '=', 'value' => 'paid']]));
        $this->assertSame(['A'], $this->search([['field' => 'archived', 'operator' => '=', 'value' => 'true']]));
    }

    public function test_range_filters_compare_numbers_as_numbers(): void
    {
        $module = $this->module();
        $this->records($module);
        Sanctum::actingAs($this->member());

        // As text, '10' and '100' sort before '9': a jsonb comparison does not.
        $this->assertSame(['B', 'C'], $this->search([['field' => 'amount', 'operator' => '>', 'value' => '9']]));
        $this->assertSame(['A', 'B'], $this->search([['field' => 'amount', 'operator' => 'lte', 'value' => 10]]));
        $this->assertSame(['B'], $this->search([['field' => 'amount', 'operator' => '!=', 'value' => '9'], ['field' => 'amount', 'operator' => '<', 'value' => '100']]));
    }

    public function test_in_and_multiselect_filters(): void
    {
        $module = $this->module();
        $this->records($module);
        Sanctum::actingAs($this->member());

        $this->assertSame(['A', 'B'], $this->search([['field' => 'amount', 'operator' => 'in', 'value' => ['9', 10]]]));
        $this->assertSame(['A', 'C'], $this->search([['field' => 'tags', 'operator' => '=', 'value' => 'urgent']]));
        $this->assertSame(['C'], $this->search([['field' => 'tags', 'operator' => '=', 'value' => ['urgent', 'export']]]));
    }

    public function test_sorting_on_a_number_field_is_numeric(): void
    {
        $module = $this->module();
        $this->records($module);
        Sanctum::actingAs($this->member());

        $ascending = $this->getJson('/api/modules/invoices/records?sort=amount&direction=asc')->assertOk();
        $this->assertSame([9, 10, 100], array_column(array_column($ascending->json('data'), 'data'), 'amount'));

        $descending = $this->getJson('/api/modules/invoices/records?sort=amount&direction=desc')->assertOk();
        $this->assertSame([100, 10, 9], array_column(array_column($descending->json('data'), 'data'), 'amount'));
    }

    public function test_uniqueness_compares_the_typed_value(): void
    {
        $module = $this->module();
        $this->records($module);
        Sanctum::actingAs($this->member());

        // `reference` is unique; the stored "B" must be found by containment.
        $this->postJson('/api/modules/invoices/records', ['reference' => 'B', 'amount' => '1'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reference');

        $created = $this->postJson('/api/modules/invoices/records', ['reference' => 'D', 'amount' => '7.5'])
            ->assertCreated();

        $this->assertSame(7.5, $created->json('data.data.amount'));
        $this->assertSame(['D'], $this->search([['field' => 'amount', 'operator' => '=', 'value' => '7.50']]));
    }

    public function test_the_manifest_filters_roles_by_jsonb_containment(): void
    {
        $this->module(['slug' => 'open', 'label' => 'Open', 'roles' => []]);
        $this->module(['slug' => 'members', 'label' => 'Members', 'roles' => ['user']]);
        $this->module(['slug' => 'managers', 'label' => 'Managers', 'roles' => ['manager']]);

        $slugs = Module::query()->visibleTo($this->member())->orderBy('slug')->pluck('slug')->all();

        $this->assertSame(['members', 'open'], $slugs);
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
            'roles' => [],
            'actions' => ['create' => true, 'edit' => true, 'delete' => true, 'search' => true],
            'fields' => [
                ['key' => 'reference', 'label' => 'Reference', 'type' => 'text', 'required' => true, 'unique' => true, 'order' => 0],
                ['key' => 'status', 'label' => 'Status', 'type' => 'select', 'order' => 1, 'options' => [
                    ['value' => 'draft', 'label' => 'Draft'],
                    ['value' => 'paid', 'label' => 'Paid'],
                ]],
                ['key' => 'amount', 'label' => 'Amount', 'type' => 'number', 'order' => 2],
                ['key' => 'archived', 'label' => 'Archived', 'type' => 'boolean', 'order' => 3],
                ['key' => 'tags', 'label' => 'Tags', 'type' => 'multiselect', 'order' => 4, 'options' => [
                    ['value' => 'urgent', 'label' => 'Urgent'],
                    ['value' => 'export', 'label' => 'Export'],
                ]],
            ],
        ], $overrides));
    }

    private function records(Module $module): void
    {
        foreach ([
            ['reference' => 'A', 'status' => 'paid', 'amount' => 9, 'archived' => true, 'tags' => ['urgent']],
            ['reference' => 'B', 'status' => 'draft', 'amount' => 10, 'archived' => false, 'tags' => []],
            ['reference' => 'C', 'status' => 'paid', 'amount' => 100, 'archived' => false, 'tags' => ['urgent', 'export']],
        ] as $data) {
            ModuleRecord::create(['module_id' => $module->id, 'data' => $data]);
        }
    }

    private function member(): User
    {
        $user = User::factory()->create([
            'email_verified_at' => now(),
            'otp_enabled' => false,
            'is_blocked' => false,
        ]);
        $user->assignRole('user');

        return $user;
    }

    /**
     * @param  array<int, array<string, mixed>>  $filters
     * @return array<int, string> the matching references, sorted
     */
    private function search(array $filters): array
    {
        $references = array_column(array_column(
            $this->postJson('/api/modules/invoices/records/search', ['filters' => $filters])->assertOk()->json('data'),
            'data'
        ), 'reference');
        sort($references);

        return $references;
    }
}
