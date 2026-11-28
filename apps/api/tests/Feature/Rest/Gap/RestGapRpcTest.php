<?php

declare(strict_types=1);

namespace Tests\Feature\Rest\Gap;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use SupabaseLaravel\Rest\Rpc\FunctionDefinition;

/**
 * `supabase.rpc()`: the SQL functions declared in `rest.functions`, called
 * under the role of the caller, and nothing else of the database.
 */
class RestGapRpcTest extends GapTestCase
{
    private int $draft;

    private int $ownerId;

    protected function setUp(): void
    {
        parent::setUp();

        $owner = $this->makeUser('user');
        $this->ownerId = $owner->id;

        $ann = $this->writeAuthor('Ann');
        $this->writePost($ann, 'One', ['tags' => '{x}']);
        $this->writePost($ann, 'Two', ['tags' => '{x,y}']);
        $this->draft = $this->writePost($ann, 'Draft', ['tags' => '{x}', 'published' => false, 'user_id' => $owner->id]);
    }

    public function test_a_function_runs_under_the_role_of_the_caller(): void
    {
        $this->assertSame('anon', $this->value($this->rest('GET', 'rpc/gap_whoami')->assertOk()));
        $this->assertSame('anon', $this->value($this->rest('POST', 'rpc/gap_whoami')->assertOk()));

        $this->actingAsUser('user');
        $this->assertSame('authenticated', $this->value($this->rest('POST', 'rpc/gap_whoami', [])->assertOk()));
    }

    public function test_an_invoker_function_sees_what_row_level_security_shows(): void
    {
        $this->assertSame(2, $this->value($this->rest('GET', 'rpc/gap_count_posts')->assertOk()), 'anon: the published posts');

        Sanctum::actingAs($this->makeUser('user'), ['*'], 'sanctum');
        $this->assertSame(2, $this->value($this->rest('POST', 'rpc/gap_count_posts')->assertOk()));
        $this->assertSame(0, $this->value($this->rest('POST', 'rpc/gap_rename', ['post_id' => $this->draft, 'new_title' => 'Stolen'])->assertOk()));
        $this->assertSame('Draft', DB::table(self::POSTS)->where('id', $this->draft)->value('title'));

        Sanctum::actingAs(User::findOrFail($this->ownerId), ['*'], 'sanctum');
        $this->assertSame(3, $this->value($this->rest('POST', 'rpc/gap_count_posts')->assertOk()), 'the owner also counts its draft');
        $this->assertSame(1, $this->value($this->rest('POST', 'rpc/gap_rename', ['post_id' => $this->draft, 'new_title' => 'Final'])->assertOk()));
        $this->assertSame('Final', DB::table(self::POSTS)->where('id', $this->draft)->value('title'));
    }

    public function test_arguments_by_name_in_the_body_or_the_query_string(): void
    {
        $this->assertSame(3, $this->value($this->rest('POST', 'rpc/gap_add', ['a' => 1, 'b' => 2])->assertOk()));
        $this->assertSame(15, $this->value($this->rest('GET', 'rpc/gap_add?a=5')->assertOk()), 'b has a default');
        $this->assertSame(7, $this->value($this->rest('GET', 'rpc/gap_add?a=5&b=2')->assertOk()));

        $response = $this->rest('HEAD', 'rpc/gap_add?a=5')->assertOk();
        $this->assertSame('', $response->getContent());
    }

    public function test_arguments_that_do_not_fit_are_a_function_that_does_not_exist(): void
    {
        $this->rest('POST', 'rpc/gap_add', ['b' => 2])
            ->assertStatus(404)
            ->assertJsonPath('code', 'PGRST202')
            ->assertJsonPath('message', 'Could not find the function public.gap_add(b) in the schema cache')
            ->assertJsonPath('hint', 'Arguments: a, [b].');

        $this->rest('POST', 'rpc/gap_add', ['a' => 1, 'c' => 2])->assertStatus(404)->assertJsonPath('code', 'PGRST202');
        $this->rest('POST', 'rpc/gap_add', [1, 2])->assertStatus(404)->assertJsonPath('code', 'PGRST202');
        $this->rest('GET', 'rpc/gap_add?b=2')->assertStatus(404)->assertJsonPath('code', 'PGRST202');

        // A value of the wrong type is PostgreSQL's own error.
        $this->rest('POST', 'rpc/gap_add', ['a' => 'x'])->assertStatus(400)->assertJsonPath('code', '22P02');
        $this->rest('POST', 'rpc/gap_add', ['a' => '1); drop table gap_posts; --'])->assertStatus(400)->assertJsonPath('code', '22P02');

        // One value has no rows to filter.
        $this->rest('GET', 'rpc/gap_add?a=1&id=eq.1')->assertStatus(400)->assertJsonPath('code', 'PGRST100');
    }

    public function test_only_declared_functions_exist(): void
    {
        $this->actingAsUser('admin');

        foreach (['gap_hidden', 'version', 'pg_sleep', 'current_setting', 'set_config', 'pg_read_file'] as $function) {
            $this->rest('POST', "rpc/{$function}", [])
                ->assertStatus(404)
                ->assertJsonPath('code', 'PGRST202');
            $this->rest('GET', "rpc/{$function}")
                ->assertStatus(404)
                ->assertJsonPath('code', 'PGRST202');
        }

        // No schema, no quoting, no call syntax in the name.
        foreach (['pg_catalog.version', 'public.gap_hidden', 'gap_whoami()', 'gap_whoami%22', 'gap_whoami;select'] as $function) {
            $this->rest('POST', "rpc/{$function}", [])->assertStatus(404);
        }
    }

    public function test_the_virtual_match_functions_keep_answering(): void
    {
        // Public table, anonymous caller: the public route reaches the table's pipeline.
        $this->rest('POST', 'rpc/match_'.self::POSTS, ['query_embedding' => [0.1]])
            ->assertStatus(404)
            ->assertJsonPath('code', 'PGRST202')
            ->assertJsonPath('hint', "The table 'gap_posts' has no vector column (pgvector).");

        $this->rest('POST', 'rpc/match_categories', ['query_embedding' => [0.1]])->assertStatus(401);

        $this->actingAsUser('user');
        $this->rest('POST', 'rpc/match_categories', ['query_embedding' => [0.1]])
            ->assertStatus(404)
            ->assertJsonPath('code', 'PGRST202')
            ->assertJsonPath('hint', "The table 'categories' has no vector column (pgvector).");
        $this->rest('POST', 'rpc/match_nope', ['query_embedding' => [0.1]])->assertStatus(404)->assertJsonPath('code', 'PGRST202');
        $this->rest('GET', 'rpc/match_categories')->assertStatus(405)->assertJsonPath('code', 'PGRST101');
    }

    public function test_a_private_function_needs_an_account(): void
    {
        $this->rest('POST', 'rpc/gap_numbers', ['n' => 2])->assertStatus(401);
        $this->rest('GET', 'rpc/gap_numbers?n=2')->assertStatus(401);
    }

    public function test_a_set_returning_function_answers_an_array(): void
    {
        $this->actingAsUser('user');

        $this->rest('POST', 'rpc/gap_numbers', ['n' => 3])->assertOk()->assertExactJson([1, 2, 3]);
        $this->rest('POST', 'rpc/gap_numbers?limit=2&offset=1', ['n' => 5])->assertOk()->assertExactJson([2, 3]);
        $this->rest('GET', 'rpc/gap_numbers?n=0')->assertOk()->assertExactJson([]);

        // No column was declared for this one.
        $this->rest('GET', 'rpc/gap_numbers?n=3&select=x')->assertStatus(400)->assertJsonPath('code', 'PGRST100');
        $this->rest('GET', 'rpc/gap_numbers?n=3&x=eq.1')->assertStatus(400)->assertJsonPath('code', 'PGRST100');
    }

    public function test_rows_of_a_function_are_selected_filtered_ordered_and_limited(): void
    {
        $response = $this->rest('POST', 'rpc/gap_posts_by_tag', ['tag' => 'x'])->assertOk();
        $this->assertSame(['One', 'Two'], $this->column($response, 'title'), 'anon: Row Level Security hides the draft');
        $this->assertSame(['x', 'y'], $response->json('1.tags'), 'PostgreSQL builds the JSON: an array stays an array');
        $this->assertTrue($response->json('0.published'));

        $this->rest('GET', 'rpc/gap_posts_by_tag?tag=x&select=label:title&order=title.desc.nullslast&limit=1')
            ->assertOk()
            ->assertExactJson([['label' => 'Two']]);

        $this->rest('POST', 'rpc/gap_posts_by_tag?select=title&title=like.T*', ['tag' => 'x'])
            ->assertOk()
            ->assertExactJson([['title' => 'Two']]);

        $this->rest('POST', 'rpc/gap_posts_by_tag?select=title&or=(title.eq.One,title.eq.Nope)', ['tag' => 'x'], ['Accept' => 'application/vnd.pgrst.object+json'])
            ->assertOk()
            ->assertExactJson(['title' => 'One']);

        $this->rest('POST', 'rpc/gap_posts_by_tag', ['tag' => 'x'], ['Accept' => 'application/vnd.pgrst.object+json'])
            ->assertStatus(406)
            ->assertJsonPath('code', 'PGRST116');

        // A column that was not declared does not exist for the API.
        $this->rest('POST', 'rpc/gap_posts_by_tag?body=eq.x', ['tag' => 'x'])->assertStatus(400)->assertJsonPath('code', '42703');
        $this->rest('POST', 'rpc/gap_posts_by_tag?select=body', ['tag' => 'x'])->assertStatus(400)->assertJsonPath('code', '42703');
        $this->rest('POST', 'rpc/gap_posts_by_tag?order=body', ['tag' => 'x'])->assertStatus(400)->assertJsonPath('code', '42703');

        Sanctum::actingAs(User::findOrFail($this->ownerId), ['*'], 'sanctum');
        $this->assertSame(['One', 'Two', 'Draft'], $this->column($this->rest('POST', 'rpc/gap_posts_by_tag', ['tag' => 'x'])->assertOk(), 'title'));
    }

    public function test_arrays_json_and_the_single_object_parameter(): void
    {
        $this->actingAsUser('user');

        $this->assertSame('a|b c|d"e\\f|{g}', $this->value($this->rest('POST', 'rpc/gap_join', ['items' => ['a', 'b c', 'd"e\\f', '{g}']])->assertOk()));
        $this->assertSame('a|b', $this->value($this->rest('GET', 'rpc/gap_join?items={a,b}')->assertOk()));

        $payload = ['a' => [1, 2], 'b' => null, 'c' => ['d' => "it's"]];
        $this->rest('POST', 'rpc/gap_echo', ['payload' => $payload])->assertOk()->assertExactJson($payload);
        $this->rest('POST', 'rpc/gap_echo', ['payload' => [1, 'two']])->assertOk()->assertExactJson([1, 'two']);

        $this->rest('POST', 'rpc/gap_echo', ['x' => 1, 'y' => ['z']], ['Prefer' => 'params=single-object'])
            ->assertOk()
            ->assertExactJson(['x' => 1, 'y' => ['z']]);
    }

    public function test_get_is_for_functions_that_do_not_write(): void
    {
        $this->actingAsUser('user');

        $this->rest('POST', 'rpc/gap_note', ['note' => 'hello'])->assertNoContent();

        $this->rest('GET', 'rpc/gap_note?note=hello')
            ->assertStatus(405)
            ->assertJsonPath('code', 'PGRST101');

        // Declared stable, volatile in the catalogue: the catalogue wins.
        $this->rest('GET', 'rpc/gap_mislabelled')
            ->assertStatus(405)
            ->assertJsonPath('code', 'PGRST101');
        $this->assertSame(1, $this->value($this->rest('POST', 'rpc/gap_mislabelled')->assertOk()));
    }

    public function test_a_call_that_would_run_under_the_connection_role_is_refused(): void
    {
        $this->actingAsUser('user');
        config(['rls.enabled' => false]);

        $this->rest('POST', 'rpc/gap_whoami')
            ->assertStatus(403)
            ->assertJsonPath('code', '42501');

        // Unless the function opted out.
        $this->assertNotContains($this->value($this->rest('POST', 'rpc/gap_unswitched')->assertOk()), ['anon', 'authenticated']);
    }

    public function test_the_definition_refuses_anything_but_plain_identifiers(): void
    {
        $invalid = [
            'bad name' => [],
            'pg_catalog.version' => [],
            'ok_arguments' => ['arguments' => ['a; drop' => 'integer']],
            'ok_types' => ['arguments' => ['a' => 'integer); drop table x; --']],
            'ok_columns' => ['columns' => ['a"b']],
            'ok_schema' => ['schema' => 'pg_catalog'],
            'ok_volatility' => ['volatility' => 'whatever'],
        ];

        foreach ($invalid as $name => $entry) {
            try {
                FunctionDefinition::fromConfig($name, $entry, ['public']);
                $this->fail("{$name} should be refused");
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('rest.functions.', $exception->getMessage());
            }
        }

        $definition = FunctionDefinition::fromConfig('fine', ['arguments' => ['a' => 'timestamp with time zone', 'b' => 'numeric(10,2)', 'c' => 'public.mood[]', 'd']], ['public']);
        $this->assertSame(['a', 'b', 'c', 'd'], array_keys($definition->arguments));
    }

    public function test_profile_headers_select_among_the_configured_schemas(): void
    {
        $this->rest('GET', 'rpc/gap_whoami', null, ['Accept-Profile' => 'public'])
            ->assertOk()
            ->assertHeader('Content-Profile', 'public');

        $this->rest('GET', self::POSTS.'?select=title', null, ['Accept-Profile' => 'public'])
            ->assertOk()
            ->assertHeader('Content-Profile', 'public');

        foreach (['pg_catalog', 'private', 'public"; drop'] as $schema) {
            $this->rest('GET', self::POSTS, null, ['Accept-Profile' => $schema])
                ->assertStatus(406)
                ->assertJsonPath('code', 'PGRST106');
            $this->rest('POST', 'rpc/gap_whoami', [], ['Content-Profile' => $schema])
                ->assertStatus(406)
                ->assertJsonPath('code', 'PGRST106');
        }

        // GET reads Accept-Profile, the other verbs Content-Profile.
        $this->rest('GET', 'rpc/gap_whoami', null, ['Content-Profile' => 'private'])->assertOk();

        // A listed schema only holds what the configuration declares in it.
        config(['rest.schemas' => ['public', 'api']]);
        $this->rest('GET', self::POSTS, null, ['Accept-Profile' => 'api'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'PGRST205')
            ->assertJsonPath('message', "Could not find the table 'api.gap_posts' in the schema cache");
        $this->rest('GET', 'rpc/gap_whoami', null, ['Accept-Profile' => 'api'])
            ->assertStatus(404)
            ->assertJsonPath('code', 'PGRST202');
    }

    private function value(TestResponse $response): mixed
    {
        return json_decode((string) $response->getContent(), true);
    }
}
