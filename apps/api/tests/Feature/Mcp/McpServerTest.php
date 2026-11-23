<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Models\Category;
use App\Models\User;
use App\Services\Tokens\AccessTokens;
use App\Services\Tokens\AccessTokenScopes;
use Illuminate\Testing\TestResponse;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Auth\AuthTestCase;

/**
 * POST /api/mcp: protocol, authentication (personal access tokens only),
 * scopes per tool, read-only mode, table restriction and error shapes.
 */
class McpServerTest extends AuthTestCase
{
    /**
     * @param  list<string>  $scopes
     * @param  array{tables?: list<string>, buckets?: list<string>}  $options
     */
    private function token(User $owner, array $scopes, array $options = []): string
    {
        return $this->app->make(AccessTokens::class)
            ->create($owner, 'assistant', $scopes, now()->addDays(30), $options['tables'] ?? null, $options['buckets'] ?? null)['plain'];
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function rpc(string $plain, array $message): TestResponse
    {
        $device = ['token' => $plain];

        return $this->send($device, 'POST', '/api/mcp', ['jsonrpc' => '2.0'] + $message);
    }

    /**
     * @return list<string>
     */
    private function toolNames(string $plain): array
    {
        $response = $this->rpc($plain, ['id' => 1, 'method' => 'tools/list'])->assertOk();

        return array_column($response->json('result.tools'), 'name');
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    private function callTool(string $plain, string $name, array $arguments = []): TestResponse
    {
        return $this->rpc($plain, ['id' => 7, 'method' => 'tools/call', 'params' => ['name' => $name, 'arguments' => $arguments]]);
    }

    public function test_initialize_announces_the_protocol_and_tools(): void
    {
        $plain = $this->token($this->makeUser(), ['mcp']);

        $this->rpc($plain, ['id' => 1, 'method' => 'initialize', 'params' => ['protocolVersion' => '2025-06-18', 'capabilities' => new \stdClass, 'clientInfo' => ['name' => 't', 'version' => '1']]])
            ->assertOk()
            ->assertJsonPath('id', 1)
            ->assertJsonPath('result.protocolVersion', '2025-06-18')
            ->assertJsonStructure(['result' => ['capabilities' => ['tools'], 'serverInfo' => ['name', 'version']]]);
    }

    public function test_notifications_get_202_without_body_and_ping_answers(): void
    {
        $plain = $this->token($this->makeUser(), ['mcp']);

        $response = $this->rpc($plain, ['method' => 'notifications/initialized']);
        $response->assertStatus(202);
        $this->assertSame('', $response->getContent());

        $this->rpc($plain, ['id' => 'abc', 'method' => 'ping'])->assertOk()->assertJsonPath('id', 'abc');
    }

    public function test_tools_list_follows_the_scopes_of_the_token(): void
    {
        $user = $this->makeUser();

        $this->assertSame([], $this->toolNames($this->token($user, ['mcp'])));

        $readOnly = $this->toolNames($this->token($user, ['mcp', 'rest:read', 'storage:read']));
        $this->assertEqualsCanonicalizing(['list_tables', 'describe_table', 'select_rows', 'list_buckets', 'list_objects'], $readOnly);

        $writer = $this->toolNames($this->token($user, ['mcp', 'rest:read', 'rest:write']));
        $this->assertContains('insert_rows', $writer);
        $this->assertContains('update_rows', $writer);
        $this->assertContains('delete_rows', $writer);
        $this->assertNotContains('list_buckets', $writer);
        $this->assertNotContains('get_logs', $writer);
    }

    public function test_admin_tools_need_the_studio_scope_and_an_admin_owner(): void
    {
        $admin = $this->makeUser('admin');
        $this->assertEqualsCanonicalizing(['get_advisors', 'get_logs'], $this->toolNames($this->token($admin, ['mcp', 'studio:read'])));
        $this->assertSame([], array_intersect(['get_advisors', 'get_logs'], $this->toolNames($this->token($admin, ['mcp', 'rest:read']))));

        $demoted = $this->makeUser('admin');
        $plain = $this->token($demoted, ['mcp', 'studio:read']);
        $demoted->syncRoles(['user']);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->assertSame([], $this->toolNames($plain));
    }

    public function test_admin_tool_is_refused_to_a_non_admin_owner(): void
    {
        $user = $this->makeUser('user');

        // A non-admin cannot even hold the scope.
        $this->assertContains('studio:read', AccessTokenScopes::ADMIN_ONLY);
        $plain = $this->token($user, ['mcp', 'rest:read']);

        $response = $this->callTool($plain, 'get_logs')->assertOk();
        $this->assertTrue($response->json('result.isError'));
        $this->assertStringContainsString('insufficient_scope', $response->json('result.content.0.text'));
    }

    public function test_admin_tools_work_for_an_administrator(): void
    {
        $plain = $this->token($this->makeUser('admin'), ['mcp', 'studio:read']);

        $logs = $this->callTool($plain, 'get_logs', ['limit' => 5])->assertOk();
        $this->assertFalse($logs->json('result.isError'));
        $this->assertIsArray(json_decode($logs->json('result.content.0.text'), true)['rows']);
    }

    public function test_requests_without_a_token_are_refused(): void
    {
        $device = ['jar' => []];

        $this->send($device, 'POST', '/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])
            ->assertStatus(401)
            ->assertJsonPath('error.code', -32001);
    }

    public function test_a_session_cookie_never_authenticates(): void
    {
        $user = $this->makeUser();
        $device = $this->browserLogin($user);

        $status = $this->send($device, 'POST', '/api/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping'])->getStatusCode();

        $this->assertContains($status, [401, 419]);
    }

    public function test_a_token_without_the_mcp_scope_is_refused(): void
    {
        $plain = $this->token($this->makeUser(), ['rest:read']);

        $this->rpc($plain, ['id' => 1, 'method' => 'ping'])
            ->assertStatus(403)
            ->assertJsonPath('error', 'insufficient_scope')
            ->assertJsonPath('required_scope', 'mcp');
    }

    public function test_get_is_not_allowed(): void
    {
        $plain = $this->token($this->makeUser(), ['mcp']);

        $this->withHeader('Authorization', 'Bearer '.$plain)->getJson('/api/mcp')->assertStatus(405)->assertHeader('Allow', 'POST');
    }

    public function test_write_tool_is_refused_to_a_read_only_token(): void
    {
        Category::query()->create(['name' => 'kept', 'slug' => 'kept']);
        $plain = $this->token($this->makeUser(), ['mcp', 'rest:read']);

        $response = $this->callTool($plain, 'insert_rows', ['table' => 'categories', 'rows' => [['name' => 'new']]])->assertOk();

        $this->assertTrue($response->json('result.isError'));
        $this->assertStringContainsString('rest:write', $response->json('result.content.0.text'));
        $this->assertSame(1, Category::query()->count());
    }

    public function test_select_rows_reads_through_the_data_api(): void
    {
        Category::query()->create(['name' => 'alpha', 'slug' => 'alpha']);
        Category::query()->create(['name' => 'beta', 'slug' => 'beta']);
        $plain = $this->token($this->makeUser(), ['mcp', 'rest:read']);

        $response = $this->callTool($plain, 'select_rows', [
            'table' => 'categories',
            'filters' => [['column' => 'name', 'op' => 'in', 'value' => ['alpha', 'gamma']]],
            'limit' => 10,
        ])->assertOk();

        $this->assertFalse($response->json('result.isError'), (string) $response->json('result.content.0.text'));
        $data = json_decode($response->json('result.content.0.text'), true);
        $this->assertSame(1, $data['count']);
        $this->assertSame('alpha', $data['rows'][0]['name']);
    }

    public function test_write_tools_work_with_a_write_token_and_need_filters(): void
    {
        $plain = $this->token($this->makeUser('admin'), ['mcp', 'rest:read', 'rest:write']);

        $inserted = $this->callTool($plain, 'insert_rows', ['table' => 'categories', 'rows' => [['name' => 'fresh', 'display_name' => 'fresh']]])->assertOk();
        $this->assertFalse($inserted->json('result.isError'), (string) $inserted->json('result.content.0.text'));
        $this->assertSame(1, Category::query()->where('name', 'fresh')->count());

        $this->callTool($plain, 'update_rows', ['table' => 'categories', 'values' => ['name' => 'x'], 'filters' => []])
            ->assertOk()->assertJsonPath('error.code', -32602);
        $this->callTool($plain, 'delete_rows', ['table' => 'categories'])
            ->assertOk()->assertJsonPath('error.code', -32602);
    }

    public function test_the_table_restriction_of_the_token_is_respected(): void
    {
        Category::query()->create(['name' => 'alpha', 'slug' => 'alpha']);
        $plain = $this->token($this->makeUser(), ['mcp', 'rest:read'], ['tables' => ['countries']]);

        $denied = $this->callTool($plain, 'select_rows', ['table' => 'categories'])->assertOk();
        $this->assertTrue($denied->json('result.isError'));

        $list = json_decode($this->callTool($plain, 'list_tables')->json('result.content.0.text'), true);
        $this->assertNotContains('categories', array_column($list['tables'], 'name'));

        $this->assertTrue($this->callTool($plain, 'describe_table', ['table' => 'categories'])->json('result.isError'));
    }

    public function test_describe_table_lists_the_columns(): void
    {
        $plain = $this->token($this->makeUser(), ['mcp', 'rest:read']);

        $data = json_decode($this->callTool($plain, 'describe_table', ['table' => 'categories'])->json('result.content.0.text'), true);

        $this->assertSame('categories', $data['table']);
        $this->assertContains('name', array_column($data['columns'], 'name'));
    }

    public function test_describe_table_shows_only_the_columns_the_data_api_shows(): void
    {
        $plain = $this->token($this->makeUser('admin'), ['mcp', 'rest:read']);

        $data = json_decode($this->callTool($plain, 'describe_table', ['table' => 'users'])->json('result.content.0.text'), true);

        $this->assertSame('users', $data['table']);
        $names = array_column($data['columns'], 'name');
        $this->assertContains('email', $names);
        $this->assertNotContains('password', $names);
        $this->assertNotContains('remember_token', $names);
        $this->assertSame([true], array_values(array_unique(array_column($data['columns'], 'readable'))));
    }

    public function test_get_logs_keeps_the_sensitive_entries_and_the_properties_out(): void
    {
        foreach (['sql.write', 'vault.revealed', 'impersonation.started', 'access_token.created'] as $event) {
            activity('studio')->event($event)->withProperties(['query' => 'ALTER ROLE x PASSWORD secret'])->log($event);
        }
        activity('studio')->event('settings.updated')->withProperties(['secret' => 'nope'])->log('settings updated');

        $plain = $this->token($this->makeUser('admin'), ['mcp', 'studio:read']);
        $rows = json_decode($this->callTool($plain, 'get_logs', ['limit' => 50])->assertOk()->json('result.content.0.text'), true)['rows'];

        $events = array_column($rows, 'event');
        $this->assertContains('settings.updated', $events);
        foreach (['sql.write', 'vault.revealed', 'impersonation.started', 'access_token.created'] as $event) {
            $this->assertNotContains($event, $events);
        }
        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('properties', $row);
        }

        $filtered = json_decode($this->callTool($plain, 'get_logs', ['event' => 'sql.write'])->json('result.content.0.text'), true);
        $this->assertSame([], $filtered['rows']);
    }

    public function test_unknown_method_and_unknown_tool_and_bad_arguments(): void
    {
        $plain = $this->token($this->makeUser(), ['mcp', 'rest:read']);

        $this->rpc($plain, ['id' => 1, 'method' => 'resources/list'])->assertOk()->assertJsonPath('error.code', -32601);
        $this->callTool($plain, 'drop_everything')->assertOk()->assertJsonPath('error.code', -32602);
        $this->callTool($plain, 'select_rows', ['table' => 'users; drop table users'])->assertOk()->assertJsonPath('error.code', -32602);
        $this->callTool($plain, 'select_rows', ['table' => 'categories', 'limit' => 5000])->assertOk()->assertJsonPath('error.code', -32602);
    }

    public function test_invalid_json_and_invalid_requests(): void
    {
        $plain = $this->token($this->makeUser(), ['mcp']);
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$plain, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];

        $this->call('POST', '/api/mcp', [], [], [], $headers, '{not json')->assertStatus(400)->assertJsonPath('error.code', -32700);
        $this->call('POST', '/api/mcp', [], [], [], $headers, '{"id":1,"method":"ping"}')->assertStatus(400)->assertJsonPath('error.code', -32600);
        $this->call('POST', '/api/mcp', [], [], [], $headers, '[{"jsonrpc":"2.0","id":1,"method":"ping"}]')->assertStatus(400)->assertJsonPath('error.code', -32600);
    }

    public function test_oversized_requests_are_refused(): void
    {
        $plain = $this->token($this->makeUser(), ['mcp']);
        $headers = ['HTTP_AUTHORIZATION' => 'Bearer '.$plain, 'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'ping', 'params' => ['pad' => str_repeat('a', 300 * 1024)]]);

        $this->call('POST', '/api/mcp', [], [], [], $headers, $body)->assertStatus(413);
    }
}
