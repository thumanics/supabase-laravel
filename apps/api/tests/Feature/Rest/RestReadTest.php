<?php

namespace Tests\Feature\Rest;

use App\Models\Category;
use App\Models\Country;
use App\Models\Menu;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * GET /rest/v1/{table}: select, embedding, filters, order, range and count.
 */
class RestReadTest extends RestTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsUser('admin');
        $this->categories(['Alpha', 'Beta', 'Gamma', 'alphabet']);
    }

    public function test_it_returns_a_plain_array_of_rows_without_the_orion_envelope(): void
    {
        $response = $this->rest('GET', 'categories')->assertOk();

        $this->assertTrue(array_is_list($response->json()));
        $this->assertCount(4, $response->json());
        $this->assertSame('Alpha', $response->json('0.name'));
        $this->assertArrayHasKey('display_name', $response->json('0'), 'the Orion resource shapes the row');
    }

    public function test_select_keeps_and_renames_columns(): void
    {
        $beta = Category::where('name', 'Beta')->value('id');

        $this->rest('GET', 'categories?select=id,label:name&name=eq.Beta')
            ->assertOk()
            ->assertExactJson([['id' => $beta, 'label' => 'Beta']]);
    }

    public function test_select_rejects_an_unknown_column(): void
    {
        $this->rest('GET', 'categories?select=id,nope')
            ->assertStatus(400)
            ->assertJsonPath('code', '42703')
            ->assertJsonStructure(['code', 'details', 'hint', 'message']);
    }

    public function test_select_refuses_a_column_hidden_by_the_resource(): void
    {
        $this->rest('GET', 'users?select=id,password')
            ->assertStatus(403)
            ->assertJsonPath('code', '42501');
    }

    public function test_embedding_follows_the_includes_whitelist(): void
    {
        $user = $this->makeUser('user', ['first_name' => 'Zoe']);

        $response = $this->rest('GET', "users?select=id,first_name,roles(name)&id=eq.{$user->id}")->assertOk();

        $response->assertExactJson([['id' => $user->id, 'first_name' => 'Zoe', 'roles' => [['name' => 'user']]]]);
    }

    public function test_nested_embedding_and_aliases(): void
    {
        $role = Role::findByName('admin', 'api');
        $role->givePermissionTo(Permission::findOrCreate('browse_admin_read', 'api'));

        $this->rest('GET', "roles?select=name,grants:permissions(name)&id=eq.{$role->id}")
            ->assertOk()
            ->assertExactJson([['name' => 'admin', 'grants' => [['name' => 'browse_admin_read']]]]);
    }

    public function test_belongs_to_embedding_returns_an_object(): void
    {
        Menu::create([
            'name' => 'Home', 'icon' => 'home', 'color' => 'blue', 'route' => '/home',
            'roles' => ['admin'], 'category_id' => Category::where('name', 'Beta')->value('id'),
        ]);

        $this->rest('GET', 'menus?select=name,category(name)')
            ->assertOk()
            ->assertExactJson([['name' => 'Home', 'category' => ['name' => 'Beta']]]);
    }

    public function test_embedding_a_relation_outside_includes_is_refused(): void
    {
        $this->rest('GET', 'countries?select=id,users(email)')
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST200');

        $this->rest('GET', 'categories?select=id,nothing(id)')
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST200');
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('categoryFilters')]
    public function test_filter_operators(string $filter, array $expected): void
    {
        $first = (int) Category::min('id');
        $filter = preg_replace_callback('/\\{(\\d)\\}/', fn (array $m): string => (string) ($first + (int) $m[1] - 1), $filter);

        $response = $this->rest('GET', 'categories?select=name&'.$filter)->assertOk();

        $this->assertSame($expected, $this->column($response, 'name'));
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function categoryFilters(): array
    {
        return [
            'eq' => ['name=eq.Gamma', ['Gamma']],
            'neq' => ['name=neq.Gamma', ['Alpha', 'Beta', 'alphabet']],
            'gt' => ['id=gt.{2}', ['Gamma', 'alphabet']],
            'gte' => ['id=gte.{2}', ['Beta', 'Gamma', 'alphabet']],
            'lt' => ['id=lt.{2}', ['Alpha']],
            'lte' => ['id=lte.{2}', ['Alpha', 'Beta']],
            'like (case sensitive, * wildcard)' => ['name=like.Al*', ['Alpha']],
            'ilike' => ['name=ilike.*ALPHA*', ['Alpha', 'alphabet']],
            'in' => ['name=in.(Beta,Gamma)', ['Beta', 'Gamma']],
            'in with quoted value' => ['name=in.("Beta","Nope, really")', ['Beta']],
            'not.eq' => ['name=not.eq.Alpha', ['Beta', 'Gamma', 'alphabet']],
            'not.in' => ['name=not.in.(Alpha,Beta)', ['Gamma', 'alphabet']],
            'not.like' => ['name=not.like.*a', ['alphabet']],
            'repeated keys (range)' => ['id=gte.{2}&id=lte.{3}', ['Beta', 'Gamma']],
            'or' => ['or=(name.eq.Alpha,id.gt.{3})', ['Alpha', 'alphabet']],
            'or with quoted value' => ['or=(name.eq."Beta",name.eq."a,b")', ['Beta']],
            'not.or (De Morgan)' => ['not.or=(name.eq.Alpha,name.eq.Beta)', ['Gamma', 'alphabet']],
            'or next to a filter' => ['id=lt.{4}&or=(name.eq.Alpha,name.eq.Gamma)', ['Alpha', 'Gamma']],
        ];
    }

    public function test_is_null_true_and_false(): void
    {
        Country::create(['country_code' => 'CI', 'country_name' => 'Ivory Coast', 'image_url' => 'ci.png', 'dial_code' => '+225', 'calling_code' => null]);
        Country::create(['country_code' => 'SN', 'country_name' => 'Senegal', 'image_url' => 'sn.png', 'dial_code' => '+221', 'calling_code' => '221']);

        $this->assertSame(['CI'], $this->column($this->rest('GET', 'atlas?calling_code=is.null')->assertOk(), 'country_code'));
        $this->assertSame(['SN'], $this->column($this->rest('GET', 'atlas?calling_code=not.is.null')->assertOk(), 'country_code'));

        $blocked = $this->makeUser('user', ['is_blocked' => true]);
        $this->assertSame([$blocked->id], $this->column($this->rest('GET', 'users?select=id&is_blocked=is.true')->assertOk(), 'id'));
        $this->assertNotContains($blocked->id, $this->column($this->rest('GET', 'users?select=id&is_blocked=is.false')->assertOk(), 'id'));
    }

    public function test_filtering_on_a_column_outside_filterable_by_is_refused(): void
    {
        $this->rest('GET', 'categories?order=eq.1')
            ->assertStatus(400)
            ->assertJsonPath('code', 'PGRST100');

        $this->rest('GET', 'categories?icon=eq.x')
            ->assertStatus(403)
            ->assertJsonPath('code', '42501')
            ->assertJsonPath('hint', "Add 'icon' to filterableBy() of App\\Http\\Controllers\\CategoryController.");

        $this->rest('GET', 'categories?nope=eq.1')
            ->assertStatus(400)
            ->assertJsonPath('code', '42703');
    }

    public function test_unsupported_syntax_is_reported(): void
    {
        $this->rest('GET', 'categories?name=eq(any).{Alpha}')->assertStatus(400)->assertJsonPath('code', 'PGRST100');
        $this->rest('GET', 'categories?name=Alpha')->assertStatus(400)->assertJsonPath('code', 'PGRST100');
        $this->rest('GET', 'categories?select=id,...menus(name)')->assertStatus(400)->assertJsonPath('code', 'PGRST100');
        $this->rest('GET', 'categories?select=id,menus(name)&menus.offset=1')->assertStatus(400)->assertJsonPath('code', 'PGRST100');
        // A filter on an embedded resource that `select=` does not embed.
        $this->rest('GET', 'categories?menus.name=eq.x')->assertStatus(400)->assertJsonPath('code', 'PGRST108');
        $this->rest('GET', 'categories?limit=-1')->assertStatus(400)->assertJsonPath('code', 'PGRST100');
    }

    public function test_order_by_several_columns_and_nulls(): void
    {
        $this->assertSame(
            ['alphabet', 'Gamma', 'Beta', 'Alpha'],
            $this->column($this->rest('GET', 'categories?select=name&order=name.desc')->assertOk(), 'name'),
        );

        Country::create(['country_code' => 'CI', 'country_name' => 'A', 'image_url' => 'x', 'dial_code' => '1', 'calling_code' => null]);
        Country::create(['country_code' => 'SN', 'country_name' => 'B', 'image_url' => 'x', 'dial_code' => '1', 'calling_code' => '221']);
        Country::create(['country_code' => 'ML', 'country_name' => 'C', 'image_url' => 'x', 'dial_code' => '1', 'calling_code' => '223']);

        $this->assertSame(
            ['CI', 'ML', 'SN'],
            $this->column($this->rest('GET', 'atlas?order=calling_code.desc.nullsfirst')->assertOk(), 'country_code'),
        );
        $this->assertSame(
            ['ML', 'SN', 'CI'],
            $this->column($this->rest('GET', 'atlas?order=calling_code.desc.nullslast,country_code.asc')->assertOk(), 'country_code'),
        );
    }

    public function test_ordering_on_a_column_outside_sortable_by_is_refused(): void
    {
        $this->rest('GET', 'categories?order=icon.asc')
            ->assertStatus(403)
            ->assertJsonPath('code', '42501');
    }

    public function test_limit_offset_and_range_header(): void
    {
        $this->assertSame(['Beta', 'Gamma'], $this->column($this->rest('GET', 'categories?select=name&limit=2&offset=1')->assertOk(), 'name'));

        $this->rest('GET', 'categories?select=name', null, ['Range' => '1-2'])
            ->assertOk()
            ->assertHeader('Content-Range', '1-2/*')
            ->assertExactJson([['name' => 'Beta'], ['name' => 'Gamma']]);
    }

    public function test_exact_count_fills_content_range(): void
    {
        $this->rest('GET', 'categories?select=name', null, ['Range' => '0-1', 'Prefer' => 'count=exact'])
            ->assertStatus(206)
            ->assertHeader('Content-Range', '0-1/4')
            ->assertHeader('Preference-Applied', 'count=exact');

        $this->rest('GET', 'categories?select=name&name=eq.Alpha', null, ['Prefer' => 'count=exact'])
            ->assertOk()
            ->assertHeader('Content-Range', '0-0/1');

        $this->rest('GET', 'categories?name=eq.None', null, ['Prefer' => 'count=exact'])
            ->assertOk()
            ->assertHeader('Content-Range', '*/0')
            ->assertExactJson([]);

        $this->rest('GET', 'categories?offset=10', null, ['Prefer' => 'count=exact'])
            ->assertStatus(416)
            ->assertJsonPath('code', 'PGRST103');
    }

    public function test_head_returns_the_count_without_a_body(): void
    {
        $response = $this->rest('HEAD', 'categories', null, ['Prefer' => 'count=exact'])->assertOk();

        $response->assertHeader('Content-Range', '0-3/4');
        $this->assertSame('', $response->getContent());
    }

    public function test_the_orion_max_limit_caps_the_rows(): void
    {
        config(['app.max_pagination' => 3]);

        $this->rest('GET', 'categories?select=id', null, ['Prefer' => 'count=exact'])
            ->assertStatus(206)
            ->assertHeader('Content-Range', '0-2/4');
    }

    public function test_single_object_accept_header(): void
    {
        $this->rest('GET', 'categories?select=slug,name&name=eq.Beta', null, ['Accept' => 'application/vnd.pgrst.object+json'])
            ->assertOk()
            ->assertHeader('Content-Type', 'application/vnd.pgrst.object+json; charset=utf-8')
            ->assertExactJson(['slug' => 'beta', 'name' => 'Beta']);

        $this->rest('GET', 'categories?select=id', null, ['Accept' => 'application/vnd.pgrst.object+json'])
            ->assertStatus(406)
            ->assertJsonPath('code', 'PGRST116')
            ->assertJsonPath('details', 'The result contains 4 rows');

        $this->rest('GET', 'categories?name=eq.None', null, ['Accept' => 'application/vnd.pgrst.object+json'])
            ->assertStatus(406);
    }

    public function test_an_unexposed_table_is_not_found(): void
    {
        $this->rest('GET', 'personal_access_tokens')
            ->assertNotFound()
            ->assertJsonPath('code', 'PGRST205');

        $this->rest('GET', 'documents')->assertNotFound();
    }
}
