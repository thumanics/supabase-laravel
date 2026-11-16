<?php

declare(strict_types=1);

namespace Tests\Feature\GraphQL;

use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Support\Facades\DB;
use Nuwave\Lighthouse\GraphQL;
use Nuwave\Lighthouse\Schema\AST\ASTBuilder;
use Nuwave\Lighthouse\Schema\SchemaBuilder;
use Nuwave\Lighthouse\Schema\Source\SchemaSourceProvider;
use Nuwave\Lighthouse\Schema\TypeRegistry;
use RuntimeException;

/**
 * The schema generated from the tables of `rest.resources`.
 */
class GraphQLSchemaTest extends GraphQLTestCase
{
    protected function setUp(): void
    {
        if ($this->name() === 'test_the_schema_is_cached_and_cleared_after_a_migration') {
            $this->bootConfig = [
                'graphql.schema_cache.enable' => true,
                'graphql.schema_cache.path' => $this->cachePath(),
            ];
        }

        parent::setUp();

        $this->actingAsUser('admin');
    }

    protected function tearDown(): void
    {
        @unlink($this->cachePath());

        parent::tearDown();
    }

    public function test_every_exposed_table_has_its_queries_and_mutations(): void
    {
        $queries = $this->fieldsOf('Query');
        $mutations = $this->fieldsOf('Mutation');

        foreach (array_keys((array) config('rest.resources')) as $table) {
            $this->assertContains($table.'Collection', $queries);
            $this->assertContains($table.'ByPk', $queries);
            $this->assertContains('insertInto'.ucfirst($table).'Collection', $mutations);
            $this->assertContains('update'.ucfirst($table).'Collection', $mutations);
            $this->assertContains('deleteFrom'.ucfirst($table).'Collection', $mutations);
        }
    }

    public function test_a_table_that_is_not_exposed_is_absent_from_the_schema(): void
    {
        // `languages` and `personal_access_tokens` exist in the database but not in rest.resources.
        $this->assertTrue(DB::getSchemaBuilder()->hasTable('languages'));

        $queries = $this->fieldsOf('Query');
        $this->assertNotContains('languagesCollection', $queries);
        $this->assertNotContains('personalAccessTokensCollection', $queries);

        $this->assertNull($this->data('{ __type(name: "Languages") { name } }')['__type']);
        $this->assertNull($this->data('{ __type(name: "PersonalAccessTokens") { name } }')['__type']);

        $response = $this->graphql('{ languagesCollection { nodes { id } } }')->assertOk()->assertJsonMissingPath('data');
        $this->assertStringStartsWith('Cannot query field "languagesCollection" on type "Query".', $response->json('errors.0.message'));
    }

    public function test_hidden_columns_are_absent_from_the_row_types(): void
    {
        foreach (['Users', 'Directory'] as $type) {
            $fields = $this->fieldsOf($type);

            $this->assertContains('email', $fields);
            $this->assertNotContains('password', $fields);
            $this->assertNotContains('remember_token', $fields);
        }

        $this->graphql('{ usersCollection { nodes { id password } } }')
            ->assertOk()
            ->assertJsonMissingPath('data')
            ->assertJsonPath('errors.0.message', 'Cannot query field "password" on type "Users".');
    }

    public function test_only_whitelisted_columns_can_be_filtered_sorted_and_written(): void
    {
        // CategoryController: filterableBy name (+ the keys), sortableBy name and created_at.
        $this->assertEqualsCanonicalizing(['id', 'slug', 'name', 'and', 'or', 'not'], $this->fieldsOf('CategoriesFilter'));
        $this->assertEqualsCanonicalizing(['id', 'slug', 'name', 'created_at'], $this->fieldsOf('CategoriesOrderBy'));

        // Mass-assignable columns only: no primary key, no timestamps.
        $writable = $this->fieldsOf('CategoriesInsertInput');
        $this->assertContains('name', $writable);
        $this->assertNotContains('id', $writable);
        $this->assertNotContains('created_at', $writable);
        $this->assertSame($writable, $this->fieldsOf('CategoriesUpdateInput'));
    }

    public function test_foreign_keys_become_relations_in_both_directions(): void
    {
        // menus.category_id references categories.id.
        $this->assertContains('category', $this->fieldsOf('Menus'));
        $this->assertContains('menusCollection', $this->fieldsOf('Categories'));

        // users.country_id is not filterable on /rest/v1: no way back from a country to its users.
        $this->assertContains('country', $this->fieldsOf('Users'));
        $this->assertNotContains('usersCollection', $this->fieldsOf('Countries'));
    }

    public function test_postgresql_types_are_mapped(): void
    {
        $data = $this->data('{ __type(name: "Menus") { fields { name type { name kind } } } }');
        $types = array_column(array_map(
            fn (array $field): array => ['name' => $field['name'], 'type' => $field['type']['name']],
            $data['__type']['fields'],
        ), 'type', 'name');

        $this->assertSame('BigInt', $types['id']);
        $this->assertSame('String', $types['name']);
        $this->assertSame('JSON', $types['roles']);
        $this->assertSame('Int', $types['order']);
        $this->assertSame('Datetime', $types['created_at']);
        $this->assertSame('Categories', $types['category']);
    }

    public function test_the_schema_is_cached_and_cleared_after_a_migration(): void
    {
        $this->assertFileDoesNotExist($this->cachePath());

        $this->data('{ __typename }');
        $this->assertFileExists($this->cachePath());

        // A later request is served from the file, without generating the schema again.
        foreach ([GraphQL::class, ASTBuilder::class, SchemaBuilder::class, TypeRegistry::class] as $singleton) {
            $this->app->forgetInstance($singleton);
        }
        $this->app->bind(SchemaSourceProvider::class, fn (): SchemaSourceProvider => new class implements SchemaSourceProvider
        {
            public function getSchemaString(): string
            {
                throw new RuntimeException('The schema was generated again.');
            }
        });
        $this->categories(['Alpha']);
        $this->menu('Home', 'Alpha');

        $data = $this->data('{ categoriesCollection(filter: {name: {eq: "Alpha"}}) { nodes { name menusCollection { nodes { name } } } } }');
        $this->assertSame([['name' => 'Alpha', 'menusCollection' => ['nodes' => [['name' => 'Home']]]]], $data['categoriesCollection']['nodes']);

        event(new MigrationsEnded('up'));
        $this->assertFileDoesNotExist($this->cachePath());
    }

    private function cachePath(): string
    {
        return sys_get_temp_dir().'/graphql-schema-test-'.getmypid().'.php';
    }
}
