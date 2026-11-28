<?php

declare(strict_types=1);

namespace Tests\Feature\EdgeFunctions;

use App\Models\EdgeFunction;
use App\Models\User;
use App\Services\Tokens\AccessTokens;
use App\Services\Tokens\AccessTokenScopes;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Spatie\Activitylog\Models\Activity;

/**
 * Studio > Edge Functions (/api/studio/edge-functions) and the CLI
 * (/api/cli/v1/functions): who may use them, what a deployment accepts,
 * the files it leaves in the functions directory, and the audit trail.
 */
class EdgeFunctionsManagementTest extends EdgeFunctionsTestCase
{
    private const URL = '/api/studio/edge-functions';

    private const CODE = "import { serve } from './_shared/serve.ts';\n\n  serve(() => new Response('hi'));\n";

    /** @var array<string, mixed> */
    private array $device = ['jar' => []];

    public function test_only_an_administrator_uses_the_screen(): void
    {
        $this->assertSame(401, $this->send($this->device, 'GET', self::URL)->status());

        $this->actAs('user');

        $this->send($this->device, 'GET', self::URL)->assertForbidden();
        $this->send($this->device, 'POST', self::URL, $this->deployment('hello'))->assertForbidden();
        $this->assertSame(0, EdgeFunction::query()->count());
        $this->assertSame([], File::directories($this->directory));
    }

    public function test_a_deployment_writes_the_files_and_is_logged(): void
    {
        $admin = $this->actAs('admin');

        $this->send($this->device, 'POST', self::URL, $this->deployment('hello', ['name' => 'Hello', 'verify_jwt' => false]))
            ->assertCreated()
            ->assertJsonPath('data.slug', 'hello')
            ->assertJsonPath('data.name', 'Hello')
            ->assertJsonPath('data.version', 1)
            ->assertJsonPath('data.verify_jwt', false)
            ->assertJsonPath('data.status', 'ACTIVE')
            ->assertJsonPath('data.files', ['_shared/serve.ts', 'index.ts'])
            ->assertJsonPath('data.url', '/functions/v1/hello');

        // Byte for byte: the global TrimStrings never touches the code.
        $this->assertSame(self::CODE, File::get($this->directory.'/hello/index.ts'));
        $this->assertSame('export const serve = Deno.serve;', File::get($this->directory.'/hello/_shared/serve.ts'));

        $logged = Activity::query()->where('event', 'edge_function.created')->first();
        $this->assertNotNull($logged);
        $this->assertSame($admin->id, $logged->causer_id);
        $this->assertSame('studio', $logged->properties['via']);
        $this->assertStringNotContainsString('Response', json_encode($logged->properties));

        $this->send($this->device, 'GET', self::URL)->assertOk()
            ->assertJsonPath('data.0.slug', 'hello')
            ->assertJsonPath('meta.enabled', true)
            ->assertJsonPath('meta.reserved', ['main']);

        $this->send($this->device, 'GET', self::URL.'/hello')->assertOk()
            ->assertJsonPath('data.sources.1', ['path' => 'index.ts', 'content' => self::CODE])
            ->assertJsonPath('data.sources_missing', false);
    }

    public function test_a_new_deployment_replaces_the_code_and_keeps_the_settings(): void
    {
        $this->actAs('admin');
        $this->send($this->device, 'POST', self::URL, $this->deployment('hello', ['verify_jwt' => false]))->assertCreated();

        $this->send($this->device, 'POST', self::URL, [
            'slug' => 'hello',
            'files' => [['path' => 'index.ts', 'content' => 'Deno.serve(() => new Response("v2"));']],
        ])->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.verify_jwt', false)->assertJsonPath('data.files', ['index.ts']);

        $this->assertSame('Deno.serve(() => new Response("v2"));', File::get($this->directory.'/hello/index.ts'));
        $this->assertFileDoesNotExist($this->directory.'/hello/_shared/serve.ts');
        $this->assertSame(['hello'], array_map('basename', File::directories($this->directory)));
        $this->assertTrue(Activity::query()->where('event', 'edge_function.deployed')->exists());
    }

    public function test_what_a_deployment_refuses(): void
    {
        $this->actAs('admin');

        foreach ([
            ['main', [], 'slug'],
            ['MAIN', [], 'slug'],
            ['_shared', [], 'slug'],
            ['bad name', [], 'slug'],
            ['../up', [], 'slug'],
            ['hello', ['files' => [['path' => '../escape.ts', 'content' => 'x']]], 'files'],
            ['hello', ['files' => [['path' => '/etc/passwd.ts', 'content' => 'x']]], 'files'],
            ['hello', ['files' => [['path' => '.env', 'content' => 'x']]], 'files'],
            ['hello', ['files' => [['path' => 'index.ts', 'content' => 'x'], ['path' => 'tool.exe', 'content' => 'x']]], 'files'],
            ['hello', ['files' => [['path' => 'index.ts', 'content' => 'x'], ['path' => 'INDEX.ts', 'content' => 'y']]], 'files'],
            ['hello', ['files' => [['path' => 'other.ts', 'content' => 'x']]], 'entrypoint'],
            ['hello', ['files' => []], 'files'],
        ] as [$slug, $override, $field]) {
            $this->send($this->device, 'POST', self::URL, array_merge($this->deployment($slug), $override))
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        config(['functions.max_files' => 1]);
        $this->send($this->device, 'POST', self::URL, $this->deployment('hello'))->assertStatus(422)->assertJsonValidationErrors('files');

        config(['functions.max_files' => 50, 'functions.max_bytes' => 10]);
        $this->send($this->device, 'POST', self::URL, $this->deployment('hello'))->assertStatus(422)->assertJsonValidationErrors('files');

        $this->assertSame(0, EdgeFunction::query()->count());
        $this->assertSame([], File::directories($this->directory));
    }

    public function test_the_settings_change_without_the_code(): void
    {
        $this->actAs('admin');
        $this->send($this->device, 'POST', self::URL, $this->deployment('hello'))->assertCreated()->assertJsonPath('data.verify_jwt', true);

        $this->send($this->device, 'PATCH', self::URL.'/hello', ['verify_jwt' => false, 'status' => 'INACTIVE'])->assertOk()
            ->assertJsonPath('data.verify_jwt', false)
            ->assertJsonPath('data.status', 'INACTIVE')
            ->assertJsonPath('data.version', 1);
        $this->send($this->device, 'PATCH', self::URL.'/hello', ['status' => 'PAUSED'])->assertStatus(422);

        $this->assertSame(self::CODE, File::get($this->directory.'/hello/index.ts'));
        $this->assertTrue(Activity::query()->where('event', 'edge_function.updated')->exists());
    }

    public function test_a_deletion_removes_the_code_of_that_function_only(): void
    {
        $this->actAs('admin');
        $this->send($this->device, 'POST', self::URL, $this->deployment('hello'))->assertCreated();
        $this->send($this->device, 'POST', self::URL, $this->deployment('other'))->assertCreated();

        $this->send($this->device, 'DELETE', self::URL.'/hello')->assertNoContent();
        $this->send($this->device, 'DELETE', self::URL.'/hello')->assertNotFound();

        $this->assertDirectoryDoesNotExist($this->directory.'/hello');
        $this->assertFileExists($this->directory.'/other/index.ts');
        $this->assertSame(['other'], EdgeFunction::query()->pluck('slug')->all());
        $this->assertTrue(Activity::query()->where('event', 'edge_function.deleted')->exists());
    }

    public function test_writes_need_a_recent_authentication(): void
    {
        $this->actAs('admin');
        $this->send($this->device, 'POST', self::URL, $this->deployment('hello'))->assertCreated();

        $this->travel(10)->minutes();

        $this->send($this->device, 'GET', self::URL)->assertOk();
        $this->send($this->device, 'GET', self::URL.'/hello')->assertOk();
        $this->send($this->device, 'POST', self::URL, $this->deployment('other'))->assertStatus(403)->assertJsonPath('reauthentication_required', true);
        $this->send($this->device, 'PATCH', self::URL.'/hello', ['verify_jwt' => false])->assertStatus(403);
        $this->send($this->device, 'POST', self::URL.'/hello/invoke', [])->assertStatus(403);
        $this->send($this->device, 'DELETE', self::URL.'/hello')->assertStatus(403);

        $this->assertSame(['hello'], EdgeFunction::query()->pluck('slug')->all());
        $this->assertTrue(EdgeFunction::query()->first()->verify_jwt);
    }

    public function test_the_test_call_shows_the_answer_of_the_function(): void
    {
        Http::fake(['*' => Http::response('{"greeting":"hi"}', 200, ['Content-Type' => 'application/json'])]);
        $this->actAs('admin');
        $this->send($this->device, 'POST', self::URL, $this->deployment('hello'))->assertCreated();

        $this->send($this->device, 'POST', self::URL.'/hello/invoke', [
            'method' => 'post',
            'path' => '/greet?lang=fr',
            'headers' => ['X-Trace' => 'abc'],
            'body' => ' {"name":"Ada"} ',
        ])->assertOk()
            ->assertJsonPath('data.status', 200)
            ->assertJsonPath('data.body', '{"greeting":"hi"}')
            ->assertJsonPath('data.headers.content-type', 'application/json')
            ->assertJsonPath('data.truncated', false);

        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === self::UPSTREAM.'/hello/greet?lang=fr'
            && $request->body() === ' {"name":"Ada"} '
            && $request->header('x-trace') === ['abc']
            && $request->header('x-sl-verify-jwt') === ['false']);
        $this->assertTrue(Activity::query()->where('event', 'edge_function.invoked')->exists());

        $this->send($this->device, 'POST', self::URL.'/hello/invoke', ['headers' => ['Bad Header' => 'x']])->assertStatus(422);

        config(['functions.upstream' => '']);
        $this->send($this->device, 'POST', self::URL.'/hello/invoke', [])->assertStatus(409)->assertJsonPath('code', 'functions_disabled');
    }

    public function test_no_access_token_reaches_the_writes_of_the_studio(): void
    {
        $admin = $this->makeUser('admin');
        $device = $this->tokenDevice($this->token($admin, [AccessTokenScopes::STUDIO_READ, AccessTokenScopes::STUDIO_WRITE]));

        $this->send($device, 'GET', self::URL)->assertOk();
        $this->send($device, 'POST', self::URL, $this->deployment('hello'))->assertForbidden()->assertJsonPath('error', 'insufficient_scope');
        $this->assertSame(0, EdgeFunction::query()->count());
    }

    public function test_the_cli_lists_deploys_and_deletes_with_its_scope(): void
    {
        $admin = $this->makeUser('admin');
        $cli = $this->tokenDevice($this->token($admin, [AccessTokenScopes::FUNCTIONS]));

        $this->send($cli, 'GET', '/api/cli/v1/functions')->assertOk()->assertJsonPath('data', []);
        $this->send($cli, 'POST', '/api/cli/v1/functions', $this->deployment('hello'))->assertCreated()->assertJsonPath('data.created', true);
        $this->send($cli, 'POST', '/api/cli/v1/functions', $this->deployment('hello'))->assertOk()->assertJsonPath('data.version', 2)->assertJsonPath('data.created', false);
        $this->send($cli, 'POST', '/api/cli/v1/functions', $this->deployment('main'))->assertStatus(422);
        $this->assertSame(self::CODE, File::get($this->directory.'/hello/index.ts'));
        $this->assertSame('cli', Activity::query()->where('event', 'edge_function.deployed')->first()?->properties['via']);

        $this->send($cli, 'DELETE', '/api/cli/v1/functions/hello')->assertStatus(422)->assertJsonPath('code', 'confirmation_required');
        $this->send($cli, 'DELETE', '/api/cli/v1/functions/hello', ['confirm' => 'hello'])->assertOk()->assertJsonPath('data.deleted', 'hello');
        $this->assertDirectoryDoesNotExist($this->directory.'/hello');

        $other = $this->tokenDevice($this->token($admin, [AccessTokenScopes::SCHEMA_READ]));
        $this->send($other, 'GET', '/api/cli/v1/functions')->assertForbidden()->assertJsonPath('error', 'insufficient_scope');

        $session = $this->browserLogin($admin);
        $this->send($session, 'GET', '/api/cli/v1/functions')->assertForbidden()->assertJsonPath('code', 'token_required');
    }

    public function test_a_directory_that_cannot_be_written_is_a_503(): void
    {
        $this->actAs('admin');
        File::put($this->directory.'/blocked', 'a file where the directory should be');
        config(['functions.path' => $this->directory.'/blocked/functions']);

        $this->send($this->device, 'POST', self::URL, $this->deployment('hello'))->assertStatus(503)->assertJsonPath('code', 'functions_storage_failed');
        $this->assertSame(0, EdgeFunction::query()->count());
    }

    private function actAs(string $role): User
    {
        $user = $this->makeUser($role);
        $this->device = $this->browserLogin($user);

        return $user;
    }

    /**
     * @param  array<string, mixed>  $override
     * @return array<string, mixed>
     */
    private function deployment(string $slug, array $override = []): array
    {
        return array_merge([
            'slug' => $slug,
            'files' => [
                ['path' => 'index.ts', 'content' => self::CODE],
                ['path' => '_shared/serve.ts', 'content' => 'export const serve = Deno.serve;'],
            ],
        ], $override);
    }

    /**
     * @param  list<string>  $scopes
     */
    private function token(User $owner, array $scopes): string
    {
        return $this->app->make(AccessTokens::class)->create($owner, 'cli', $scopes, now()->addDay(), null, null, null)['plain'];
    }
}
