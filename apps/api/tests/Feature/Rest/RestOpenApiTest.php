<?php

declare(strict_types=1);

namespace Tests\Feature\Rest;

use App\Models\Country;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Orion\Http\Requests\Request as OrionRequest;
use Orion\Http\Resources\Resource as OrionResource;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;

/**
 * OpenAPI description of /rest/v1: `php artisan rest:openapi` (every exposed
 * table) and GET /rest/v1/ (PostgREST's root endpoint, limited to the
 * tables the caller may list). Tables missing from config/rest.php never
 * appear.
 */
class RestOpenApiTest extends RestTestCase
{
    private const EXPOSED = ['atlas', 'categories', 'countries', 'menus', 'modules', 'permissions', 'roles', 'users'];

    private const NOT_EXPOSED = ['module_records', 'auth_sessions', 'storage_objects', 'migrations', 'personal_access_tokens', 'model_has_roles'];

    public function test_the_command_describes_every_exposed_table_and_nothing_else(): void
    {
        $document = $this->generate();

        $this->assertSame('3.1.0', $document['openapi']);
        $this->assertSame(['title', 'version', 'description'], array_keys($document['info']));
        $this->assertStringEndsWith('/rest/v1', $document['servers'][0]['url']);
        $this->assertSame(['/', ...array_map(fn (string $table): string => '/'.$table, self::EXPOSED)], array_keys($document['paths']));

        foreach (self::NOT_EXPOSED as $table) {
            $this->assertArrayNotHasKey('/'.$table, $document['paths']);
            $this->assertArrayNotHasKey($table, $document['components']['schemas']);
        }

        foreach (self::EXPOSED as $table) {
            $this->assertSame(['get', 'post', 'patch', 'delete'], array_keys($document['paths']['/'.$table]), $table);
            foreach (['', '.insert', '.update'] as $suffix) {
                $this->assertSame('object', $document['components']['schemas'][$table.$suffix]['type'], $table.$suffix);
            }
        }

        $this->assertReferencesResolve($document);
    }

    public function test_columns_carry_their_postgresql_type_nullability_and_key(): void
    {
        $schemas = $this->generate()['components']['schemas'];

        $country = $schemas['countries']['properties'];
        $this->assertSame(['type' => 'integer', 'format' => 'bigint', 'description' => 'Primary key.'], $country['id']);
        $this->assertSame(['type' => 'string', 'format' => 'character varying', 'maxLength' => 10], $country['country_code']);
        $this->assertSame(['string', 'null'], $country['calling_code']['type']);
        $this->assertSame(['string', 'null'], $country['created_at']['type']);
        $this->assertSame('timestamp without time zone', $country['created_at']['format']);

        // json/jsonb: any JSON value, null included whatever the column's
        // nullability (a NOT NULL jsonb may hold the JSON null): no `type`.
        $this->assertSame(['format' => 'json'], $schemas['menus']['properties']['roles']);
        $this->assertSame(['format' => 'jsonb'], $schemas['modules']['properties']['fields']);
        $this->assertSame('boolean', $schemas['modules']['properties']['is_enabled']['type']);

        // Inserts require the non-null columns without default; updates nothing.
        $this->assertSame(['country_code', 'country_name', 'image_url', 'dial_code'], $schemas['countries.insert']['required']);
        $this->assertArrayNotHasKey('required', $schemas['countries.update']);
        // Timestamps are not mass assignable: Eloquent sets them.
        $this->assertArrayNotHasKey('created_at', $schemas['countries.insert']['properties']);
        // The key stays (upserts match on it) but says a plain insert/update ignores it.
        $this->assertStringContainsString('only matches the existing row of an upsert', $schemas['countries.insert']['properties']['id']['description']);
        $this->assertStringContainsString('an update ignores it', $schemas['countries.update']['properties']['id']['description']);
        $this->assertSame('Primary key.', $schemas['countries']['properties']['id']['description']);
    }

    public function test_hidden_attributes_are_not_part_of_a_row(): void
    {
        $schemas = $this->generate()['components']['schemas'];

        $this->assertArrayNotHasKey('password', $schemas['users']['properties']);
        $this->assertArrayNotHasKey('remember_token', $schemas['users']['properties']);
        $this->assertArrayHasKey('email', $schemas['users']['properties']);
        // Still writable, like the API does.
        $this->assertArrayHasKey('password', $schemas['users.insert']['properties']);
    }

    public function test_operations_list_the_parameters_really_supported(): void
    {
        $document = $this->generate();
        $get = $document['paths']['/categories']['get'];
        $names = array_column($get['parameters'], 'name');
        $refs = array_column($get['parameters'], '$ref');

        // Row filters: the controller's filterableBy() plus the keys (id, and slug, its Orion key) only.
        $this->assertContains('name', $names);
        $this->assertContains('id', $names);
        $this->assertContains('slug', $names);
        $this->assertNotContains('icon', $names);
        $this->assertContains('order', $names);
        foreach (['select', 'limit', 'offset', 'range', 'preferCount', 'or', 'and'] as $parameter) {
            $this->assertContains('#/components/parameters/'.$parameter, $refs);
        }
        $this->assertSame(['200', '206', '400', '401', '403', '406', '416'], array_map('strval', array_keys($get['responses'])));
        $this->assertArrayHasKey('application/vnd.pgrst.object+json', $get['responses']['200']['content']);

        $post = $document['paths']['/categories']['post'];
        $this->assertContains('#/components/parameters/on_conflict', array_column($post['parameters'], '$ref'));
        $this->assertCount(2, $post['requestBody']['content']['application/json']['schema']['oneOf']);

        $error = $document['components']['schemas']['Error'];
        $this->assertSame(['code', 'details', 'hint', 'message'], $error['required']);

        // Public tables may be read anonymously; the others need credentials.
        $this->assertContains([], $document['paths']['/atlas']['get']['security']);
        $this->assertArrayNotHasKey('security', $document['paths']['/categories']['get']);
    }

    public function test_an_anonymous_caller_only_sees_the_public_tables_it_may_list(): void
    {
        $response = $this->rest('GET', '')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/openapi+json; charset=utf-8');

        $this->assertSame(['/', '/atlas'], array_keys($response->json('paths')));
        $this->assertSame(['atlas', 'atlas.insert', 'atlas.update', 'Error'], array_keys($response->json('components.schemas')));
    }

    public function test_a_private_table_stays_hidden_from_anonymous_callers_even_when_its_policy_admits_guests(): void
    {
        $this->exposeGuestListablePrivateTable();

        // Only the `public` flag keeps it out: GuestReadablePolicy lets guests list.
        $this->assertSame(['/', '/atlas'], $this->paths($this->rest('GET', '')->assertOk()));

        $this->actingAsUser('user');
        $this->assertContains('/atlas_private', $this->paths($this->rest('GET', '')->assertOk()));
    }

    public function test_an_unverified_account_only_sees_the_public_tables(): void
    {
        $this->exposeGuestListablePrivateTable();
        $user = $this->makeUser('user', ['email_verified_at' => null]);
        Sanctum::actingAs($user, ['*'], 'sanctum');

        // Its private routes answer 400 (EnsureEmailIsVerified), so the document is the anonymous one.
        $this->rest('GET', 'atlas_private')->assertStatus(400);
        $response = $this->rest('GET', '')->assertOk();
        $this->assertSame(['/', '/atlas'], $this->paths($response));
        $this->assertSame(['atlas', 'atlas.insert', 'atlas.update', 'Error'], array_keys($response->json('components.schemas')));
    }

    public function test_an_account_waiting_for_its_second_factor_gets_no_document(): void
    {
        $user = $this->makeUser('user');
        DB::table('users')->where('id', $user->id)->update(['otp_enabled' => true]);
        Sanctum::actingAs($user, ['*'], 'sanctum');

        $this->rest('GET', '')->assertForbidden()->assertJsonMissingPath('paths')->assertJsonStructure(['code', 'details', 'hint', 'message']);
    }

    public function test_a_blocked_account_gets_no_document(): void
    {
        $user = $this->makeUser('user', ['is_blocked' => true]);
        Sanctum::actingAs($user, ['*'], 'sanctum');

        $this->rest('GET', '')->assertForbidden()->assertJsonMissingPath('paths')->assertJsonStructure(['code', 'details', 'hint', 'message']);
    }

    public function test_a_signed_in_caller_sees_the_tables_its_policies_let_it_list(): void
    {
        $this->actingAsUser('user');
        $paths = $this->paths($this->rest('GET', '')->assertOk());

        $this->assertContains('/categories', $paths);
        $this->assertContains('/countries', $paths);
        // UserPolicy::viewAny is admin-only.
        $this->assertNotContains('/users', $paths);
        $this->assertNoUnexposedTable($paths);
    }

    public function test_an_admin_sees_every_exposed_table_but_never_an_unexposed_one(): void
    {
        $this->actingAsUser('admin');
        $paths = $this->paths($this->rest('GET', '')->assertOk());

        $this->assertContains('/users', $paths);
        $this->assertNoUnexposedTable($paths);
    }

    public function test_the_root_endpoint_can_be_disabled(): void
    {
        config(['rest.openapi_mode' => 'disabled']);

        $this->rest('GET', '')
            ->assertNotFound()
            ->assertJsonPath('code', 'PT404')
            ->assertJsonStructure(['code', 'details', 'hint', 'message']);
    }

    /**
     * `atlas_private`: the countries table again, NOT public, with the policy
     * of `atlas` (guests may list). Non-public tables use the catch-all
     * private routes, so registering it after boot is enough.
     */
    private function exposeGuestListablePrivateTable(): void
    {
        config(['rest.resources.atlas_private' => [
            'model' => Country::class,
            'policy' => GuestReadablePolicy::class,
            'request' => OrionRequest::class,
            'resource' => OrionResource::class,
        ]]);
        $this->app->instance(ResourceRegistry::class, new ResourceRegistry((array) config('rest.resources')));
    }

    /**
     * @return array<string, mixed>
     */
    private function generate(): array
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'openapi');

        try {
            $this->artisan('rest:openapi', ['--output' => $path])->assertSuccessful();

            return json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
        } finally {
            @unlink($path);
        }
    }

    /**
     * @return list<string>
     */
    private function paths(TestResponse $response): array
    {
        return array_keys($response->json('paths'));
    }

    /**
     * @param  list<string>  $paths
     */
    private function assertNoUnexposedTable(array $paths): void
    {
        foreach (self::NOT_EXPOSED as $table) {
            $this->assertNotContains('/'.$table, $paths);
        }
    }

    /**
     * Every `$ref` points into the document.
     *
     * @param  array<string, mixed>  $document
     */
    private function assertReferencesResolve(array $document): void
    {
        $refs = [];
        array_walk_recursive($document, function (mixed $value, string|int $key) use (&$refs): void {
            if ($key === '$ref') {
                $refs[] = (string) $value;
            }
        });
        $this->assertNotEmpty($refs);

        foreach (array_unique($refs) as $ref) {
            $this->assertStringStartsWith('#/', $ref);
            $node = $document;
            foreach (explode('/', substr($ref, 2)) as $segment) {
                $this->assertIsArray($node, $ref);
                $this->assertArrayHasKey($segment, $node, "Unresolved {$ref}");
                $node = $node[$segment];
            }
        }
    }
}
