<?php

declare(strict_types=1);

namespace Tests\Feature\GraphQL;

use App\Models\Category;
use App\Models\Country;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Queries: filters, order, pagination, lookup by primary key and relations.
 */
class GraphQLQueryTest extends GraphQLTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->actingAsUser('admin');
        $this->categories(['Alpha', 'Beta', 'Gamma', 'alphabet']);
    }

    public function test_a_collection_returns_the_rows_of_the_data_api(): void
    {
        $data = $this->data('{ categoriesCollection(orderBy: [{name: AscNullsLast}]) { nodes { id name slug order } } }');

        $this->assertSame(['Alpha', 'Beta', 'Gamma', 'alphabet'], array_column($data['categoriesCollection']['nodes'], 'name'));
        // bigint travels as a string, like in pg_graphql.
        $this->assertSame((string) Category::where('name', 'Alpha')->value('id'), $data['categoriesCollection']['nodes'][0]['id']);
        $this->assertSame(1, $data['categoriesCollection']['nodes'][0]['order']);
    }

    /**
     * @param  list<string>  $expected
     */
    #[DataProvider('filters')]
    public function test_filter_operators(string $filter, array $expected): void
    {
        $first = (int) Category::min('id');
        $filter = (string) preg_replace_callback('/#(\d)/', fn (array $match): string => (string) ($first + (int) $match[1] - 1), $filter);

        $data = $this->data("{ categoriesCollection(filter: {$filter}, orderBy: [{id: AscNullsLast}]) { nodes { name } } }");

        $this->assertSame($expected, array_column($data['categoriesCollection']['nodes'], 'name'));
    }

    /**
     * @return array<string, array{0: string, 1: list<string>}>
     */
    public static function filters(): array
    {
        return [
            'eq' => ['{name: {eq: "Beta"}}', ['Beta']],
            'neq' => ['{name: {neq: "Beta"}}', ['Alpha', 'Gamma', 'alphabet']],
            'gt' => ['{id: {gt: #2}}', ['Gamma', 'alphabet']],
            'gte' => ['{id: {gte: "#2"}}', ['Beta', 'Gamma', 'alphabet']],
            'lt' => ['{id: {lt: #2}}', ['Alpha']],
            'lte' => ['{id: {lte: #2}}', ['Alpha', 'Beta']],
            'in' => ['{id: {in: [#1, #3]}}', ['Alpha', 'Gamma']],
            'like' => ['{name: {like: "Alpha%"}}', ['Alpha']],
            'ilike' => ['{name: {ilike: "alpha%"}}', ['Alpha', 'alphabet']],
            'is not null' => ['{name: {is: NOT_NULL}, id: {lte: #1}}', ['Alpha']],
            'two operators on one column' => ['{id: {gt: #1, lt: #4}}', ['Beta', 'Gamma']],
            'or' => ['{or: [{name: {eq: "Alpha"}}, {name: {eq: "Gamma"}}]}', ['Alpha', 'Gamma']],
            'and' => ['{and: [{id: {gte: #2}}, {name: {ilike: "%a"}}]}', ['Beta', 'Gamma']],
            'not' => ['{not: {name: {in: ["Alpha", "Beta"]}}}', ['Gamma', 'alphabet']],
        ];
    }

    public function test_is_null_filters_on_a_nullable_column(): void
    {
        Country::create(['country_code' => 'CI', 'country_name' => 'Ivory Coast', 'image_url' => 'ci.png', 'dial_code' => '+225', 'calling_code' => '225']);
        Country::create(['country_code' => 'SN', 'country_name' => 'Senegal', 'image_url' => 'sn.png', 'dial_code' => '+221']);

        $data = $this->data('{
            nulls: atlasCollection(filter: {calling_code: {is: NULL}}) { nodes { country_code } }
            set: atlasCollection(filter: {calling_code: {is: NOT_NULL}}) { nodes { country_code } }
            neither: atlasCollection(filter: {not: {calling_code: {is: NULL}}, country_code: {eq: "SN"}}) { nodes { country_code } }
        }');

        $this->assertSame(['SN'], array_column($data['nulls']['nodes'], 'country_code'));
        $this->assertSame(['CI'], array_column($data['set']['nodes'], 'country_code'));
        $this->assertSame([], $data['neither']['nodes']);
    }

    public function test_order_and_offset_pagination(): void
    {
        $query = 'query ($first: Int, $offset: Int) {
            categoriesCollection(orderBy: [{name: DescNullsLast}], first: $first, offset: $offset) {
                totalCount
                pageInfo { hasNextPage hasPreviousPage }
                nodes { name }
            }
        }';

        $page = $this->data($query, ['first' => 3, 'offset' => 0])['categoriesCollection'];
        $this->assertSame(['alphabet', 'Gamma', 'Beta'], array_column($page['nodes'], 'name'));
        $this->assertSame(4, $page['totalCount']);
        $this->assertSame(['hasNextPage' => true, 'hasPreviousPage' => false], $page['pageInfo']);

        $page = $this->data($query, ['first' => 3, 'offset' => 3])['categoriesCollection'];
        $this->assertSame(['Alpha'], array_column($page['nodes'], 'name'));
        $this->assertSame(4, $page['totalCount']);
        $this->assertSame(['hasNextPage' => false, 'hasPreviousPage' => true], $page['pageInfo']);

        // Past the last row: an empty page, the count is still known.
        $page = $this->data($query, ['first' => 3, 'offset' => 10])['categoriesCollection'];
        $this->assertSame([], $page['nodes']);
        $this->assertSame(4, $page['totalCount']);
    }

    public function test_the_page_size_has_a_default_and_a_hard_maximum(): void
    {
        config(['graphql.default_page_size' => 2, 'graphql.max_page_size' => 3]);

        $this->assertCount(2, $this->data('{ categoriesCollection { nodes { id } } }')['categoriesCollection']['nodes']);
        $this->assertCount(3, $this->data('{ categoriesCollection(first: 500) { nodes { id } } }')['categoriesCollection']['nodes']);

        $this->graphql('{ categoriesCollection(first: -1) { nodes { id } } }')
            ->assertOk()
            ->assertJsonPath('errors.0.extensions.code', 'PGRST100');
    }

    public function test_the_total_is_only_counted_when_asked(): void
    {
        $counts = 0;
        DB::listen(function ($query) use (&$counts): void {
            $counts += (int) str_contains($query->sql, 'count(*)');
        });

        $this->data('{ categoriesCollection { nodes { id } } }');
        $this->assertSame(0, $counts);

        $this->data('{ categoriesCollection { totalCount } }');
        $this->assertSame(1, $counts);
    }

    public function test_a_row_is_found_by_its_primary_key(): void
    {
        $beta = Category::where('name', 'Beta')->value('id');

        $data = $this->data('query ($id: BigInt!) { categoriesByPk(id: $id) { id name } missing: categoriesByPk(id: 999999) { id } }', ['id' => $beta]);

        $this->assertSame(['id' => (string) $beta, 'name' => 'Beta'], $data['categoriesByPk']);
        $this->assertNull($data['missing']);
    }

    public function test_relations_follow_foreign_keys_in_both_directions(): void
    {
        $this->menu('Home', 'Beta');
        $this->menu('Admin', 'Beta');
        $this->menu('Reports', 'Gamma');

        $data = $this->data('{
            menusCollection(orderBy: [{name: AscNullsLast}]) { nodes { name category { name } } }
            categoriesCollection(orderBy: [{name: AscNullsLast}]) {
                nodes {
                    name
                    menusCollection(orderBy: [{name: DescNullsLast}]) { totalCount nodes { name category { name } } }
                    filtered: menusCollection(filter: {name: {eq: "Home"}}, first: 1) { totalCount pageInfo { hasNextPage } nodes { name } }
                }
            }
        }');

        $this->assertSame([
            ['name' => 'Admin', 'category' => ['name' => 'Beta']],
            ['name' => 'Home', 'category' => ['name' => 'Beta']],
            ['name' => 'Reports', 'category' => ['name' => 'Gamma']],
        ], $data['menusCollection']['nodes']);

        $categories = array_column($data['categoriesCollection']['nodes'], null, 'name');
        $this->assertSame(['totalCount' => 0, 'nodes' => []], $categories['Alpha']['menusCollection']);
        $this->assertSame([
            'totalCount' => 2,
            'nodes' => [
                ['name' => 'Home', 'category' => ['name' => 'Beta']],
                ['name' => 'Admin', 'category' => ['name' => 'Beta']],
            ],
        ], $categories['Beta']['menusCollection']);
        $this->assertSame(['totalCount' => 1, 'pageInfo' => ['hasNextPage' => false], 'nodes' => [['name' => 'Home']]], $categories['Beta']['filtered']);
        $this->assertSame(0, $categories['Gamma']['filtered']['totalCount']);
    }

    public function test_relations_are_batched(): void
    {
        $this->menu('Home', 'Alpha');
        $this->menu('Admin', 'Beta');
        $this->menu('Reports', 'Gamma');

        $reads = ['menus' => 0, 'categories' => 0];
        DB::listen(function ($query) use (&$reads): void {
            foreach (array_keys($reads) as $table) {
                $reads[$table] += (int) (preg_match('/^select .* from "'.$table.'"/', $query->sql) === 1);
            }
        });

        $data = $this->data('{ categoriesCollection { nodes { name menusCollection { nodes { name category { name } } } } } }');

        $this->assertCount(4, $data['categoriesCollection']['nodes']);
        // One read of the categories, one of the menus of the four categories,
        // one of the categories of the three menus (plus the eager load of
        // ManageMenuController's own index query): never one per row.
        $this->assertSame(['menus' => 1, 'categories' => 3], $reads);
    }

    public function test_a_relation_read_is_bounded(): void
    {
        $this->menu('Home', 'Beta');
        $this->menu('Admin', 'Beta');
        config(['graphql.max_related_rows' => 1]);

        $this->graphql('{ categoriesCollection { nodes { name menusCollection { nodes { name } } } } }')
            ->assertOk()
            ->assertJsonPath('errors.0.message', "Too many related rows in 'menus'")
            ->assertJsonPath('data', null);
    }

    public function test_a_column_outside_the_whitelists_cannot_be_filtered_or_sorted(): void
    {
        // `icon` is neither in filterableBy() nor in sortableBy() of CategoryController.
        $this->graphql('{ categoriesCollection(filter: {icon: {eq: "x"}}) { nodes { id } } }')
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonCount(1, 'errors');

        $this->graphql('{ categoriesCollection(orderBy: [{icon: AscNullsLast}]) { nodes { id } } }')
            ->assertOk()
            ->assertJsonPath('data', null)
            ->assertJsonCount(1, 'errors');
    }

    public function test_variables_and_several_operations_are_supported(): void
    {
        $response = $this->postJson('/graphql/v1', [
            'query' => 'query A { categoriesCollection(first: 1) { nodes { name } } } query B($name: String!) { categoriesCollection(filter: {name: {eq: $name}}) { nodes { name } } }',
            'operationName' => 'B',
            'variables' => ['name' => 'Gamma'],
        ])->assertOk();

        $this->assertSame([['name' => 'Gamma']], $response->json('data.categoriesCollection.nodes'));
    }
}
