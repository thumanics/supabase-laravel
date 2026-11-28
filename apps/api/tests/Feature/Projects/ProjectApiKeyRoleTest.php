<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Http\Middleware\VerifyProjectApiKey;
use App\Models\Country;
use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectApiKey;
use App\Models\User;
use App\Platform\ProjectApiKeys;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Orion\Http\Requests\Request as OrionRequest;
use Orion\Http\Resources\Resource as OrionResource;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Rest\GuestReadablePolicy;

/**
 * The kind of a project API key picks the database role, as Supabase does:
 * a secret key without a user runs as `service_role` (bypasses RLS), a
 * publishable key stays `anon` (or `authenticated` with a user), a secret
 * key sent by a browser is a 401, and nothing changes without a key.
 *
 * Proven on a public /rest/v1 table (`atlas` over countries, whose row
 * policies only serve `authenticated`) and on a throw-away `rls` route that
 * reports the role.
 */
class ProjectApiKeyRoleTest extends ProjectsTestCase
{
    private const HOST = 'a.projects.test';

    private PlatformProject $project;

    private string $publishable;

    private string $secret;

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../../bootstrap/app.php';

        $app->booting(function () use ($app): void {
            $app['config']->set('rest.resources.atlas', [
                'model' => Country::class,
                'policy' => GuestReadablePolicy::class,
                'request' => OrionRequest::class,
                'resource' => OrionResource::class,
                'public' => true,
                'filterable' => ['country_code'],
                'sortable' => ['country_code'],
            ]);
            $app['config']->set('rest.functions.key_role_probe', ['volatility' => 'stable', 'public' => true]);
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        Role::findOrCreate('user', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->installPlatform();
        config(['projects.mode' => 'registry']);
        $this->project = $this->registerProject('a', self::HOST);

        [, $this->publishable] = app(ProjectApiKeys::class)->create($this->project->id, ProjectApiKey::PUBLISHABLE, 'web');
        [, $this->secret] = app(ProjectApiKeys::class)->create($this->project->id, ProjectApiKey::SECRET, 'server');

        Route::middleware(['rls'])->get('_keys/context', fn (Request $request) => [
            'pg_user' => DB::selectOne('select current_user as u')->u,
            'service' => VerifyProjectApiKey::actsAsService($request),
            'kind' => VerifyProjectApiKey::keyOf($request)?->kind,
        ]);

        Country::create(['country_code' => 'CI', 'country_name' => 'Ivory Coast', 'image_url' => 'ci.png', 'dial_code' => '+225']);
        Country::create(['country_code' => 'SN', 'country_name' => 'Senegal', 'image_url' => 'sn.png', 'dial_code' => '+221']);

        DB::unprepared("create function key_role_probe() returns text language sql stable as 'select current_user::text'");
        DB::unprepared('grant execute on function key_role_probe() to anon, authenticated, service_role');
    }

    public function test_the_secret_key_reaches_rpc_and_graphql_as_service_role(): void
    {
        $this->fetch('/rest/v1/rpc/key_role_probe', ['apikey' => $this->secret])->assertOk()->assertExactJson(['service_role']);
        $this->fetch('/rest/v1/rpc/key_role_probe', ['apikey' => $this->publishable])->assertOk()->assertExactJson(['anon']);

        $query = ['query' => '{ atlasCollection(orderBy: [{country_code: AscNullsLast}]) { nodes { country_code } } }'];

        $this->app['auth']->forgetGuards();
        $this->atHost(self::HOST)->postJson('/graphql/v1', $query, ['apikey' => $this->secret])
            ->assertOk()
            ->assertJsonPath('data.atlasCollection.nodes', [['country_code' => 'CI'], ['country_code' => 'SN']]);

        $this->app['auth']->forgetGuards();
        $this->atHost(self::HOST)->postJson('/graphql/v1', $query, ['apikey' => $this->publishable])
            ->assertOk()
            ->assertJsonPath('data.atlasCollection.nodes', []);
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function fetch(string $uri, array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->atHost(self::HOST)->getJson($uri, $headers);
    }

    public function test_a_secret_key_reads_the_rows_a_policy_hides_from_anon(): void
    {
        foreach ([['apikey' => $this->secret], ['apikey' => $this->secret, 'Authorization' => 'Bearer '.$this->secret], ['Authorization' => 'Bearer '.$this->secret]] as $headers) {
            $this->fetch('/rest/v1/atlas?select=country_code&order=country_code', $headers)
                ->assertOk()
                ->assertExactJson([['country_code' => 'CI'], ['country_code' => 'SN']]);

            $this->fetch('/_keys/context', $headers)->assertOk()
                ->assertExactJson(['pg_user' => 'service_role', 'service' => true, 'kind' => ProjectApiKey::SECRET]);
        }
    }

    public function test_a_publishable_key_stays_anon(): void
    {
        foreach ([['apikey' => $this->publishable], ['Authorization' => 'Bearer '.$this->publishable]] as $headers) {
            $this->fetch('/rest/v1/atlas?select=country_code', $headers)->assertOk()->assertExactJson([]);
            $this->fetch('/_keys/context', $headers)->assertOk()
                ->assertExactJson(['pg_user' => 'anon', 'service' => false, 'kind' => ProjectApiKey::PUBLISHABLE]);
        }
    }

    public function test_a_user_wins_over_the_key(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);

        foreach ([$this->publishable, $this->secret] as $key) {
            Sanctum::actingAs($user, ['*'], 'sanctum');

            $this->atHost(self::HOST)->getJson('/_keys/context', ['apikey' => $key])
                ->assertOk()
                ->assertJsonPath('pg_user', 'authenticated');
        }
    }

    public function test_a_secret_key_is_refused_from_a_browser(): void
    {
        foreach ([
            ['Origin' => 'https://app.example.test'],
            ['Sec-Fetch-Mode' => 'cors', 'Sec-Fetch-Site' => 'cross-site'],
            ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36'],
        ] as $browser) {
            $this->fetch('/rest/v1/atlas', ['apikey' => $this->secret] + $browser)
                ->assertUnauthorized()
                ->assertJsonPath('code', 'secret_key_in_browser');

            // A publishable key is meant for browsers.
            $this->fetch('/_keys/context', ['apikey' => $this->publishable] + $browser)
                ->assertOk()
                ->assertJsonPath('pg_user', 'anon');
        }
    }

    /**
     * Node's fetch (undici) sends `Sec-Fetch-Mode: cors` and a `node` user
     * agent from a server: that is not a browser.
     */
    public function test_a_secret_key_works_from_node_fetch_on_a_server(): void
    {
        $this->fetch('/_keys/context', ['apikey' => $this->secret, 'Sec-Fetch-Mode' => 'cors', 'User-Agent' => 'node'])
            ->assertOk()
            ->assertJsonPath('pg_user', 'service_role');
    }

    public function test_nothing_changes_without_a_key(): void
    {
        $this->fetch('/rest/v1/atlas?select=country_code')->assertOk()->assertExactJson([]);
        $this->fetch('/_keys/context')->assertOk()->assertExactJson(['pg_user' => 'anon', 'service' => false, 'kind' => null]);

        // An `apikey` that is not a project key is ignored, as before.
        $this->fetch('/_keys/context', ['apikey' => 'an-old-anon-key'])->assertOk()->assertJsonPath('pg_user', 'anon');
    }
}
