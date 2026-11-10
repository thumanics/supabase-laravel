<?php

declare(strict_types=1);

namespace Tests\Feature\Rest;

use Illuminate\Support\Facades\DB;
use SupabaseLaravel\Rest\Http\Resources\ExposedTableResource;
use SupabaseLaravel\Rest\Schema\Column;
use SupabaseLaravel\Rest\Schema\ExposedTable;

/**
 * Studio catalogue: GET /rest/v1/admin/tables (every exposed table with its
 * readable columns) and GET /rest/v1/admin/tables/{table}/policies
 * (pg_policies). Administrators only; hidden attributes never appear.
 */
class RestAdminTablesTest extends RestTestCase
{
    public function test_an_anonymous_caller_is_refused(): void
    {
        $this->rest('GET', 'admin/tables')
            ->assertStatus(401)
            ->assertJsonStructure(['code', 'details', 'hint', 'message']);

        $this->rest('GET', 'admin/tables/users/policies')->assertStatus(401);
    }

    public function test_a_regular_user_is_refused_with_a_postgrest_error(): void
    {
        $this->actingAsUser('user');

        $this->rest('GET', 'admin/tables')
            ->assertStatus(403)
            ->assertJsonPath('code', '42501')
            ->assertJsonStructure(['code', 'details', 'hint', 'message']);

        $this->rest('GET', 'admin/tables/users/policies')
            ->assertStatus(403)
            ->assertJsonPath('code', '42501');
    }

    public function test_a_blocked_administrator_is_refused(): void
    {
        $this->actingAsUser('admin')->forceFill(['is_blocked' => true])->save();

        $this->rest('GET', 'admin/tables')->assertStatus(403);
        $this->rest('GET', 'admin/tables/users/policies')->assertStatus(403);
    }

    public function test_nobody_is_an_administrator_when_no_admin_role_is_configured(): void
    {
        $this->actingAsUser('admin');
        config(['rest.admin_roles' => []]);

        $this->rest('GET', 'admin/tables')->assertStatus(403)->assertJsonPath('code', '42501');
        $this->rest('GET', 'admin/tables/users/policies')->assertStatus(403);
    }

    public function test_a_primary_key_the_rows_do_not_carry_is_not_announced(): void
    {
        $column = fn (string $name, bool $primaryKey): Column => new Column($name, 1, 'bigint', 'int8', false, false, false, null, $primaryKey);
        $table = fn (array $readable): ExposedTable => new ExposedTable(
            'things', 'things', false, [$column('id', true), $column('label', false)], $readable, [], [], [],
        );

        $visible = (new ExposedTableResource($table(['id', 'label'])))->toArray(request());
        $hidden = (new ExposedTableResource($table(['label'])))->toArray(request());

        $this->assertSame(['id'], $visible['primary_key']);
        $this->assertSame([], $hidden['primary_key']);
        $this->assertSame(['label'], array_column($hidden['columns'], 'name'));
    }

    public function test_an_administrator_lists_every_exposed_table_with_its_columns(): void
    {
        $this->actingAsUser('admin');

        $response = $this->rest('GET', 'admin/tables')->assertOk();
        $tables = collect($response->json('data'))->keyBy('name');

        $this->assertSame(
            ['atlas', 'categories', 'countries', 'menus', 'modules', 'permissions', 'roles', 'users'],
            $tables->keys()->all(),
        );
        foreach (['module_records', 'auth_sessions', 'storage_objects', 'migrations', 'model_has_roles'] as $table) {
            $this->assertArrayNotHasKey($table, $tables->all());
        }

        $countries = $tables['countries'];
        $this->assertSame('countries', $countries['table']);
        $this->assertFalse($countries['public']);
        $this->assertTrue($tables['atlas']['public']);
        $this->assertSame(['id'], $countries['primary_key']);

        $columns = collect($countries['columns'])->keyBy('name');
        $this->assertSame([
            'name' => 'id', 'type' => 'int8', 'data_type' => 'bigint', 'array' => false, 'nullable' => false,
            'generated' => false, 'max_length' => null, 'enum_values' => [], 'primary_key' => true,
            'writable' => true, 'upsert_only' => true, 'filterable' => true, 'sortable' => true,
        ], collect($columns['id'])->except('default')->all());
        $this->assertStringStartsWith('nextval(', (string) $columns['id']['default']);
        $this->assertSame('varchar', $columns['country_code']['type']);
        $this->assertSame(10, $columns['country_code']['max_length']);
        $this->assertFalse($columns['country_code']['primary_key']);
        $this->assertTrue($columns['calling_code']['nullable']);
        $this->assertSame('timestamp', $columns['created_at']['type']);
        // Timestamps are not mass assignable: Eloquent sets them.
        $this->assertFalse($columns['created_at']['writable']);
        $this->assertFalse($columns['created_at']['upsert_only']);

        // The fixture whitelists four filterable and two sortable columns.
        $atlas = collect($tables['atlas']['columns'])->keyBy('name');
        $this->assertTrue($atlas['country_name']['filterable']);
        $this->assertFalse($atlas['country_name']['sortable']);
        $this->assertTrue($atlas['calling_code']['sortable']);
        $this->assertFalse($atlas['image_url']['filterable']);
    }

    public function test_hidden_attributes_never_leak_in_the_catalogue(): void
    {
        $this->actingAsUser('admin');

        $users = collect($this->rest('GET', 'admin/tables')->json('data'))->firstWhere('name', 'users');
        $names = array_column($users['columns'], 'name');

        $this->assertContains('email', $names);
        $this->assertNotContains('password', $names);
        $this->assertNotContains('remember_token', $names);
        $this->assertStringNotContainsString('password', json_encode($users, JSON_THROW_ON_ERROR));
    }

    public function test_an_administrator_reads_the_row_policies_of_a_table(): void
    {
        $this->actingAsUser('admin');

        // `atlas` is the countries table under another name: RestTestCase gives
        // the anon role a SELECT policy on it, rolled back with the test.
        $response = $this->rest('GET', 'admin/tables/atlas/policies')->assertOk();

        $this->assertSame('atlas', $response->json('data.name'));
        $this->assertSame('countries', $response->json('data.table'));
        $this->assertIsBool($response->json('data.rls_enabled'));
        $this->assertIsBool($response->json('data.rls_forced'));

        $policy = collect($response->json('data.policies'))->firstWhere('name', 'atlas_select_anon');
        $this->assertNotNull($policy);
        $this->assertSame('SELECT', $policy['command']);
        $this->assertTrue($policy['permissive']);
        $this->assertSame(['anon'], $policy['roles']);
        $this->assertSame('true', $policy['using']);
        $this->assertNull($policy['check']);

        // Same catalogue as PostgreSQL's.
        $this->assertCount(
            (int) DB::table('pg_policies')->where('tablename', 'countries')->count(),
            $response->json('data.policies'),
        );
    }

    public function test_the_policies_of_an_unexposed_table_answer_404(): void
    {
        $this->actingAsUser('admin');

        $this->rest('GET', 'admin/tables/module_records/policies')
            ->assertStatus(404)
            ->assertJsonPath('code', 'PGRST205');
    }
}
