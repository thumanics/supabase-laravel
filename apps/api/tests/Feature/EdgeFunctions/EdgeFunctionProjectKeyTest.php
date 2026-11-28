<?php

declare(strict_types=1);

namespace Tests\Feature\EdgeFunctions;

use App\Models\EdgeFunction;
use App\Models\Platform\ProjectApiKey;
use App\Platform\ProjectApiKeys;
use App\Services\EdgeFunctions\EdgeFunctionStore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Projects\ProjectsTestCase;

/**
 * Registry mode: a key of the project is a caller that verify_jwt accepts
 * (supabase-js sends it as `apikey` and as the bearer), the key of nobody
 * is refused before the function, and the code of a project other than the
 * installation is looked up under _projects/<ref>/ (which needs the relay
 * secret: without it the runtime would trust any caller's directory).
 */
class EdgeFunctionProjectKeyTest extends ProjectsTestCase
{
    private const HOST = 'a.projects.test';

    private string $publishable;

    protected function setUp(): void
    {
        parent::setUp();

        $this->installPlatform();
        config(['projects.mode' => 'registry']);
        $project = $this->registerProject('a', self::HOST);
        [, $this->publishable] = app(ProjectApiKeys::class)->create($project->id, ProjectApiKey::PUBLISHABLE, 'web');

        config(['functions.upstream' => 'http://edge-runtime.test:9000', 'functions.relay_secret' => 'relay-secret-for-tests-0123456789']); // gitleaks:allow (test value)

        $files = ['index.ts' => 'Deno.serve(() => new Response("ok"));'];
        EdgeFunction::query()->create([
            'slug' => 'hello', 'name' => 'hello', 'verify_jwt' => true, 'entrypoint' => 'index.ts', 'version' => 1,
            'status' => EdgeFunction::ACTIVE, 'checksum' => EdgeFunctionStore::checksum($files), 'files' => ['index.ts'], 'size' => 36,
        ]);
    }

    public function test_a_key_of_the_project_reaches_a_function_that_verifies_the_jwt(): void
    {
        Http::fake(['*' => Http::response('ok')]);

        $this->send('POST', '/functions/v1/hello', ['apikey' => $this->publishable, 'Authorization' => 'Bearer '.$this->publishable])->assertOk();

        Http::assertSent(fn (Request $request): bool => $request->header('authorization') === ['Bearer '.$this->publishable]
            && $request->header('apikey') === [$this->publishable]
            && $request->header('x-sl-function-dir') === ['_projects/'.str_repeat('a', 20).'/hello']
            && $request->header('x-sl-relay') === ['relay-secret-for-tests-0123456789']);
    }

    /**
     * Without the secret, anybody who reaches the runtime could name the
     * directory of another project: a project's function is refused.
     */
    public function test_a_project_function_is_refused_without_the_relay_secret(): void
    {
        Http::fake(['*' => Http::response('ok')]);
        config(['functions.relay_secret' => '']);

        $this->send('POST', '/functions/v1/hello', ['apikey' => $this->publishable])
            ->assertStatus(503)
            ->assertJsonPath('code', 'functions_relay_secret_required')
            ->assertHeader('x-relay-error', 'true');

        Http::assertNothingSent();
    }

    public function test_without_a_key_or_with_a_wrong_one_nothing_reaches_the_function(): void
    {
        Http::fake(['*' => Http::response('ok')]);

        $this->send('POST', '/functions/v1/hello')->assertUnauthorized()->assertJsonPath('code', 'unauthorized');
        $this->send('POST', '/functions/v1/hello', ['apikey' => substr($this->publishable, 0, -1).'_'])->assertUnauthorized()->assertJsonPath('code', 'invalid_api_key');

        Http::assertNothingSent();
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function send(string $method, string $uri, array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->atHost(self::HOST)->json($method, $uri, [], $headers);
    }
}
