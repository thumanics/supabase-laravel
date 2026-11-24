<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Projects\ProjectContext;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

class ResolveProjectTest extends ProjectsTestCase
{
    /** @var list<array{string, string, mixed}> what ran at the end of a request, and in which project */
    public static array $seen = [];

    public static function probe(string $what): void
    {
        self::$seen[] = [$what, app(ProjectContext::class)->current()->ref, config('cors.allowed_origins')];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->installPlatform();
        config(['projects.mode' => 'registry']);
    }

    public function test_the_installation_served_in_registry_mode_is_the_one_served_in_single_mode(): void
    {
        $host = (string) parse_url((string) config('app.url'), PHP_URL_HOST);
        $database = config('database.connections.pgsql');
        $origins = config('cors.allowed_origins');
        $stateful = config('sanctum.stateful');
        $issuer = config('supabase-auth.jwt.issuer');

        $this->atHost($host)->get('/up')->assertOk();

        $this->assertSame($database, config('database.connections.pgsql'));
        $this->assertSame($origins, config('cors.allowed_origins'));
        $this->assertSame($stateful, config('sanctum.stateful'));
        $this->assertSame($issuer, config('supabase-auth.jwt.issuer'));
        $this->assertSame(0, $this->app->make(ProjectContext::class)->depth(), 'the context is left once the response is sent');
    }

    public function test_an_unknown_host_is_a_404(): void
    {
        $this->atHost('nobody.projects.test')->getJson('/up')
            ->assertNotFound()
            ->assertJsonPath('code', 'project_not_found');
    }

    public function test_a_suspended_project_is_a_503(): void
    {
        $this->registerProject('s', 'suspended.projects.test', status: 'suspended');

        $this->atHost('suspended.projects.test')->getJson('/up')
            ->assertStatus(503)
            ->assertJsonPath('code', 'project_suspended');
    }

    public function test_a_project_being_created_is_a_503(): void
    {
        $this->registerProject('p', 'creating.projects.test', status: 'provisioning');

        $this->atHost('creating.projects.test')->getJson('/up')
            ->assertStatus(503)
            ->assertJsonPath('code', 'project_provisioning');
    }

    public function test_an_active_project_is_served_and_the_context_is_left_afterwards(): void
    {
        $this->registerProject('a', 'a.projects.test', cors: ['https://app-a.test']);

        $this->atHost('a.projects.test')->get('/up')->assertOk();

        $this->assertSame(0, $this->app->make(ProjectContext::class)->depth());
    }

    public function test_what_a_request_defers_to_the_end_still_runs_inside_its_project(): void
    {
        $this->registerProject('a', 'a.projects.test', cors: ['https://app-a.test']);
        $this->registerProject('b', 'b.projects.test', cors: ['https://app-b.test']);
        $context = $this->app->make(ProjectContext::class);
        self::$seen = [];

        Route::get('/_probe/deferred', function () {
            // What PhoneOtpController does to send its code once the answer has left.
            app()->terminating(function (): void {
                self::probe('terminating');

                // Deferred again, during termination itself.
                app()->terminating(fn () => self::probe('nested'));
                dispatch(fn () => self::probe('after response of a callback'))->afterResponse();
            });

            dispatch(fn () => self::probe('after response'))->afterResponse();

            return response()->json(['ref' => app(ProjectContext::class)->current()->ref]);
        });

        $a = str_repeat('a', 20);
        $this->atHost('a.projects.test')->getJson('/_probe/deferred')->assertOk()->assertJsonPath('ref', $a);

        $this->assertSame([
            ['terminating', $a, ['https://app-a.test']],
            ['after response', $a, ['https://app-a.test']],
            ['nested', $a, ['https://app-a.test']],
            ['after response of a callback', $a, ['https://app-a.test']],
        ], self::$seen);
        $this->assertSame(0, $context->depth(), 'left once everything deferred has run');

        // The same process serves another project next: the callbacks of the
        // first request are still registered and change nothing.
        self::$seen = [];
        $b = str_repeat('b', 20);
        $this->atHost('b.projects.test')->getJson('/_probe/deferred')->assertOk()->assertJsonPath('ref', $b);

        $this->assertSame([$b], array_values(array_unique(array_column(self::$seen, 1))));
        $this->assertContains(['terminating', $b, ['https://app-b.test']], self::$seen);
        $this->assertContains(['after response of a callback', $b, ['https://app-b.test']], self::$seen);
        $this->assertSame(0, $context->depth());
    }

    public function test_a_request_whose_termination_never_ran_does_not_hold_the_next_one(): void
    {
        $this->registerProject('a', 'a.projects.test');
        $this->registerProject('b', 'b.projects.test');
        $context = $this->app->make(ProjectContext::class);

        // Handled, never terminated: its project is still entered.
        $this->app->make(Kernel::class)->handle(Request::create('http://a.projects.test/up'));
        $this->assertSame(1, $context->depth());

        $this->atHost('b.projects.test')->get('/up')->assertOk();

        $this->assertSame(0, $context->depth(), 'both are left, and the termination ends');
    }

    public function test_the_project_header_is_refused(): void
    {
        $this->registerProject('a', 'a.projects.test');

        $this->atHost('a.projects.test', ['HTTP_X_PROJECT_REF' => str_repeat('a', 20)])->getJson('/up')
            ->assertForbidden()
            ->assertJsonPath('code', 'project_header_refused');
    }

    public function test_the_console_host_belongs_to_no_project(): void
    {
        config(['projects.console_host' => 'console.projects.test']);

        $this->atHost('console.projects.test')->get('/up')->assertOk();

        // The API of the installation (project 1) is not served there: a
        // suspended project 1 must not stay reachable through the console.
        $this->atHost('console.projects.test')->getJson('/api/settings/public')
            ->assertNotFound()
            ->assertJsonPath('code', 'project_not_found');
    }

    public function test_the_origin_of_a_project_is_refused_by_another(): void
    {
        $this->registerProject('a', 'a.projects.test', cors: ['https://app-a.test'], stateful: ['app-a.test']);
        $this->registerProject('b', 'b.projects.test', cors: ['https://app-b.test'], stateful: ['app-b.test']);

        $preflight = fn (string $host, string $origin) => $this->call('OPTIONS', 'http://'.$host.'/api/anything', [], [], [], [
            'HTTP_HOST' => $host,
            'HTTP_ORIGIN' => $origin,
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);

        $this->assertSame('https://app-a.test', $preflight('a.projects.test', 'https://app-a.test')->headers->get('Access-Control-Allow-Origin'));
        $this->assertSame('https://app-b.test', $preflight('b.projects.test', 'https://app-b.test')->headers->get('Access-Control-Allow-Origin'));

        // With a single allowed origin the CORS service always answers that
        // origin: the foreign one is never echoed, so the browser refuses.
        $this->assertNotSame('https://app-a.test', $preflight('b.projects.test', 'https://app-a.test')->headers->get('Access-Control-Allow-Origin'));
        $this->assertNotSame('https://app-b.test', $preflight('a.projects.test', 'https://app-b.test')->headers->get('Access-Control-Allow-Origin'));
    }
}
