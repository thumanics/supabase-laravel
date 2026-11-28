<?php

declare(strict_types=1);

namespace Tests\Feature\Studio;

use App\Services\Tokens\AccessTokens;
use App\Services\Tokens\AccessTokenScopes;
use SupabaseLaravel\Rest\Rpc\FunctionRegistry;
use Tests\Feature\Auth\AuthTestCase;

/**
 * Studio > API docs: an administrator reads the tables and the SQL functions
 * of the Data API with their columns, taken from the OpenAPI generator.
 */
class ApiDocsTest extends AuthTestCase
{
    private const URL = '/api/studio/api-docs';

    public function test_an_administrator_reads_the_tables_with_their_columns_and_the_functions(): void
    {
        $this->app->instance(FunctionRegistry::class, new FunctionRegistry([
            'add_numbers' => ['arguments' => ['a' => 'integer', 'b' => 'integer', 'note' => 'text'], 'optional' => ['note'], 'volatility' => 'immutable', 'public' => true],
        ], ['public']));

        $device = $this->browserLogin($this->makeUser('admin'));
        $response = $this->send($device, 'GET', self::URL)->assertOk();

        $response->assertJsonPath('data.meta.rest_url', rtrim((string) config('app.url'), '/').'/rest/v1')
            ->assertJsonPath('data.meta.api_url', rtrim((string) config('app.url'), '/'))
            ->assertJsonPath('data.meta.schema', 'public');

        $resources = collect($response->json('data.resources'));
        $users = $resources->firstWhere('name', 'users');
        $this->assertSame('table', $users['kind']);
        $this->assertContains('select', $users['operations']);
        $id = collect($users['columns'])->firstWhere('name', 'id');
        $this->assertTrue($id['primary_key']);
        $this->assertFalse($id['nullable']);
        $this->assertSame('Primary key.', $id['description']);
        $this->assertNotSame('', $id['type']);
        $this->assertNotNull(collect($users['columns'])->firstWhere('name', 'email'));
        $this->assertArrayNotHasKey('password', collect($users['columns'])->where('readable', true)->pluck('name', 'name')->all());

        $function = $resources->firstWhere('name', 'add_numbers');
        $this->assertSame('rpc', $function['kind']);
        $this->assertTrue($function['read_only']);
        $this->assertSame([
            ['name' => 'a', 'type' => 'integer', 'required' => true],
            ['name' => 'b', 'type' => 'integer', 'required' => true],
            ['name' => 'note', 'type' => 'text', 'required' => false],
        ], $function['arguments']);
    }

    public function test_only_an_administrator_reads_it(): void
    {
        $guest = ['jar' => []];
        $this->send($guest, 'GET', self::URL)->assertStatus(401);

        $member = $this->browserLogin($this->makeUser());
        $this->send($member, 'GET', self::URL)->assertStatus(403);

        $admin = $this->makeUser('admin');
        $token = ['token' => app(AccessTokens::class)->create($admin, 'read', AccessTokenScopes::ALL, now()->addDay())['plain']];
        $this->assertContains($this->send($token, 'GET', self::URL)->getStatusCode(), [200, 403]);
    }
}
