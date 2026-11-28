<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Models\Platform\PlatformProject;
use App\Models\User;
use App\Projects\Auth\ProjectKeyManager;
use App\Projects\ConsoleProject;
use App\Projects\Project;
use App\Projects\ProjectContext;
use App\Projects\ProjectRegistry;
use App\Projects\ProjectSecrets;
use App\Services\Chat\PhoenixRealtime;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Http\Client\Request;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use SupabaseLaravel\Auth\Services\KeyManager;
use SupabaseLaravel\Realtime\Facades\Realtime;

/**
 * Step 8: what a project broadcasts goes to its own tenant of the realtime
 * server, signed with its own secret; the tokens it gives its accounts open
 * nothing in another project. The server itself is faked: what is checked is
 * where each message is sent and what each token is signed with.
 */
class ProjectRealtimeTest extends ProjectsTestCase
{
    private const INSTALLATION_SECRET = 'the-secret-of-the-installation-32-chars';

    private const SECRET_A = 'the-secret-of-project-a-of-32-characters';

    private const SECRET_B = 'the-secret-of-project-b-of-32-characters';

    private const HOST_A = 'a.projects.test';

    private const HOST_B = 'b.projects.test';

    private const HOST_C = 'c.projects.test';

    private PlatformProject $a;

    private PlatformProject $b;

    private PlatformProject $c;

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../../bootstrap/app.php';

        // Before routes/channels.php registers its callbacks on the driver.
        $app->booting(function () use ($app): void {
            $app['config']->set([
                'broadcasting.default' => 'phoenix',
                'chat.phoenix.enabled' => true,
                'chat.phoenix.url' => 'http://phoenix.test:4000',
                'chat.phoenix.host' => 'realtime-dev.test',
                'chat.phoenix.ws_url' => 'ws://realtime-dev.test:4000/socket',
                'chat.phoenix.jwt_secret' => self::INSTALLATION_SECRET,
            ]);
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->installPlatform();
        config(['projects.mode' => 'registry']);

        $this->a = $this->registerProject('a', self::HOST_A);
        $this->b = $this->registerProject('b', self::HOST_B);
        $this->c = $this->registerProject('c', self::HOST_C);

        $secrets = app(ProjectSecrets::class);
        $this->a->forceFill(['realtime_tenant' => 'tenant-a'])->save();
        $this->b->forceFill(['realtime_tenant' => 'tenant-b'])->save();
        $secrets->put($this->a->id, ProjectSecrets::REALTIME_JWT_SECRET, self::SECRET_A);
        $secrets->put($this->b->id, ProjectSecrets::REALTIME_JWT_SECRET, self::SECRET_B);
        // C has a secret but no tenant on the server: no realtime.
        $secrets->put($this->c->id, ProjectSecrets::REALTIME_JWT_SECRET, 'the-secret-of-project-c-of-32-characters');

        Http::fake(['*' => Http::response(['ok' => true], 202)]);
    }

    private function project(PlatformProject $record): Project
    {
        return app(ProjectRegistry::class)->toProject($record->refresh());
    }

    private function context(): ProjectContext
    {
        return app(ProjectContext::class);
    }

    private static function signedWith(string $token, string $secret): bool
    {
        [$header, $payload, $signature] = explode('.', $token);

        return hash_equals(rtrim(strtr(base64_encode(hash_hmac('sha256', $header.'.'.$payload, $secret, true)), '+/', '-_'), '='), $signature);
    }

    /** @return array<string, mixed> */
    private static function claims(string $token): array
    {
        return json_decode((string) base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), true);
    }

    /** @return list<array{host: string, secret: string|null, topics: list<string>}> */
    private function sent(): array
    {
        $sent = [];

        foreach (Http::recorded() as [$request]) {
            /** @var Request $request */
            $token = substr($request->header('Authorization')[0] ?? '', 7);
            $secret = null;

            foreach (['installation' => self::INSTALLATION_SECRET, 'a' => self::SECRET_A, 'b' => self::SECRET_B] as $name => $candidate) {
                if (self::signedWith($token, $candidate)) {
                    $secret = $name;
                }
            }

            $sent[] = ['host' => $request->header('Host')[0] ?? '', 'secret' => $secret, 'topics' => array_column($request->data()['messages'], 'topic')];
        }

        return $sent;
    }

    private function signIn(): User
    {
        Role::findOrCreate('user', 'api');
        $user = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $user->assignRole('user');
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_a_broadcast_of_a_project_goes_to_its_tenant_with_its_secret(): void
    {
        $broadcast = static fn () => Broadcast::connection()->broadcast(['private-user.7'], 'Something', ['value' => 1]);

        $this->context()->run($this->project($this->a), $broadcast);
        $this->assertSame([['host' => 'tenant-a.test', 'secret' => 'a', 'topics' => ['private-user.7']]], $this->sent());

        $this->context()->run($this->project($this->b), $broadcast);
        $this->assertSame(['host' => 'tenant-b.test', 'secret' => 'b', 'topics' => ['private-user.7']], $this->sent()[1]);

        // The installation keeps its tenant and its secret.
        $broadcast();
        $this->assertSame(['host' => 'realtime-dev.test', 'secret' => 'installation', 'topics' => ['private-user.7']], $this->sent()[2]);
    }

    public function test_a_project_without_a_tenant_broadcasts_nowhere(): void
    {
        $this->context()->run($this->project($this->c), function (): void {
            $this->assertFalse(app(PhoenixRealtime::class)->enabled());
            Broadcast::connection()->broadcast(['private-user.7'], 'Something', []);
            $this->assertFalse(app(PhoenixRealtime::class)->send([['topic' => 'private-user.7', 'event' => 'x', 'payload' => [], 'private' => true]]));
        });

        // A tenant without its secret is no better: never the secret of the installation.
        $this->c->forceFill(['realtime_tenant' => 'tenant-c'])->save();
        DB::connection('platform')->table('project_secrets')->where('project_id', $this->c->id)->delete();
        app(ProjectSecrets::class)->flush();

        $this->context()->run($this->project($this->c), function (): void {
            $this->assertFalse(app(PhoenixRealtime::class)->enabled());
            Broadcast::connection()->broadcast(['private-user.7'], 'Something', []);
        });

        Http::assertNothingSent();

        $this->atHost(self::HOST_C);
        $this->signIn();
        $this->postJson('/api/broadcasting/phoenix', ['channels' => ['private-user.1']])->assertOk()->assertExactJson(['data' => ['enabled' => false]]);
    }

    public function test_a_shared_pusher_application_is_switched_off_for_a_project(): void
    {
        config(['broadcasting.default' => 'pusher']);

        $this->assertSame('null', $this->context()->run($this->project($this->a), fn () => config('broadcasting.default')));
        $this->assertSame('pusher', config('broadcasting.default'));

        $installation = app(ProjectRegistry::class)->findByRef($this->context()->base()->ref);
        $this->assertNotNull($installation);
        $this->assertSame('pusher', $this->context()->run($installation, fn () => config('broadcasting.default')));

        config(['projects.realtime.allow_shared_broadcaster' => true]);
        $this->assertSame('pusher', $this->context()->run($this->project($this->a), fn () => config('broadcasting.default')));
    }

    public function test_the_token_of_a_project_opens_nothing_in_another(): void
    {
        $user = $this->signIn();
        $channels = ['channels' => ["private-user.{$user->id}", 'private-user.999999']];

        $ofA = $this->atHost(self::HOST_A)->postJson('/api/broadcasting/phoenix', $channels)->assertOk()->json('data');
        $ofB = $this->atHost(self::HOST_B)->postJson('/api/broadcasting/phoenix', $channels)->assertOk()->json('data');

        $this->assertSame('ws://tenant-a.test:4000/socket', $ofA['url']);
        $this->assertSame('ws://tenant-b.test:4000/socket', $ofB['url']);
        $this->assertSame(["private-user.{$user->id}"], $ofA['topics']);

        // The server of a tenant checks the signature with the secret of that tenant.
        $this->assertTrue(self::signedWith($ofA['token'], self::SECRET_A));
        $this->assertFalse(self::signedWith($ofA['token'], self::SECRET_B), 'the token of A is refused by the tenant of B');
        $this->assertFalse(self::signedWith($ofA['token'], self::INSTALLATION_SECRET));
        $this->assertTrue(self::signedWith($ofB['token'], self::SECRET_B));
        $this->assertFalse(self::signedWith($ofB['token'], self::SECRET_A), 'from B, a topic of A cannot be joined');

        $this->assertSame($this->a->ref, self::claims($ofA['token'])['ref']);
        $this->assertSame($this->b->ref, self::claims($ofB['token'])['ref']);
        $this->assertSame(["private-user.{$user->id}"], self::claims($ofA['token'])['topics']);
    }

    public function test_the_changes_of_a_project_are_sent_to_its_tenant_only(): void
    {
        // Both projects share the database of the tests: one is active at a time.
        $installation = PlatformProject::query()->where('ref', $this->context()->base()->ref)->firstOrFail();
        PlatformProject::query()->whereKey([$installation->id, $this->b->id, $this->c->id])->update(['status' => 'suspended']);

        DB::statement('select realtime.send(?::jsonb, ?, ?, ?)', [json_encode(['id' => 1]), 'order.saved', 'orders.1', true]);
        $this->assertSame(0, Artisan::call('projects:realtime-listen', ['--drain' => true]), Artisan::output());

        $sent = $this->sent();
        $this->assertCount(1, $sent);
        $this->assertSame(['tenant-a.test', 'a'], [$sent[0]['host'], $sent[0]['secret']]);
        $this->assertSame(0, $this->context()->depth());

        PlatformProject::query()->whereKey($this->a->id)->update(['status' => 'suspended']);
        PlatformProject::query()->whereKey($this->b->id)->update(['status' => 'active']);

        DB::statement('select realtime.send(?::jsonb, ?, ?, ?)', [json_encode(['id' => 2]), 'order.saved', 'orders.2', true]);
        $this->assertSame(0, Artisan::call('projects:realtime-listen', ['--drain' => true]), Artisan::output());

        $sent = $this->sent();
        $this->assertCount(2, $sent, 'what A already sent is not sent again by B');
        $this->assertSame(['tenant-b.test', 'b'], [$sent[1]['host'], $sent[1]['secret']]);
        $this->assertSame(0, Realtime::drain());
    }

    public function test_one_listener_runs_per_active_project(): void
    {
        $this->registerProject('s', 'suspended.projects.test', status: 'suspended');
        Sleep::fake(syncWithCarbon: true);

        $started = [];
        Process::fake(function (PendingProcess $process) use (&$started) {
            $started[] = [$process->environment[ConsoleProject::VARIABLE] ?? null, $process->command[2] ?? null];

            return Process::describe()->iterations(1000);
        });

        $this->assertSame(0, Artisan::call('projects:realtime-listen', ['--timeout' => 5]), Artisan::output());

        $this->assertEqualsCanonicalizing(
            [[$this->context()->base()->ref, 'realtime:listen'], [$this->a->ref, 'realtime:listen'], [$this->b->ref, 'realtime:listen'], [$this->c->ref, 'realtime:listen']],
            $started,
        );
    }

    public function test_the_tenant_of_a_project_is_set_from_the_console(): void
    {
        $this->assertSame(0, Artisan::call('projects:realtime-tenant', ['ref' => $this->c->ref]));
        $this->assertSame($this->c->ref, $this->c->refresh()->realtime_tenant);
        $this->assertStringNotContainsString('the-secret-of-project-c', Artisan::output());

        $this->assertSame(1, Artisan::call('projects:realtime-tenant', ['ref' => $this->c->ref, '--tenant' => 'tenant-a']), 'the tenant of another project');
        $this->assertSame(1, Artisan::call('projects:realtime-tenant', ['ref' => $this->c->ref, '--tenant' => 'Not A Label']));

        $this->assertTrue($this->context()->run($this->project($this->c), fn (): bool => app(PhoenixRealtime::class)->enabled()));

        $this->assertSame(0, Artisan::call('projects:realtime-tenant', ['ref' => $this->c->ref, '--off' => true]));
        $this->assertFalse($this->context()->run($this->project($this->c), fn (): bool => app(PhoenixRealtime::class)->enabled()));
    }

    public function test_the_tenant_of_a_project_gets_its_jwks_and_an_anon_key_of_its_own(): void
    {
        app(ProjectSecrets::class)->put($this->a->id, ProjectSecrets::JWT_KEYS, app(ProjectKeyManager::class)->newKeyring());
        $kids = $this->context()->run($this->project($this->a), fn (): array => array_column(app(KeyManager::class)->jwks()['keys'], 'kid'));
        $this->assertNotEmpty($kids);
        $this->assertNotSame(array_column(app(KeyManager::class)->jwks()['keys'], 'kid'), $kids, 'not the keys of the installation');

        // Run again on a project with a tenant, the command keeps it.
        $this->assertSame(0, Artisan::call('projects:realtime-tenant', ['ref' => $this->a->ref, '--sync' => true, '--anon-key' => true]));
        $output = Artisan::output();
        $this->assertSame('tenant-a', $this->a->refresh()->realtime_tenant);
        $this->assertStringContainsString('Tenant tenant-a updated', $output);
        $this->assertStringContainsString('No host of the project starts with tenant-a', $output);

        $put = null;
        foreach (Http::recorded() as [$request]) {
            /** @var Request $request */
            $this->assertSame('http://phoenix.test:4000/api/tenants/tenant-a', $request->url());
            $this->assertTrue(self::signedWith(substr($request->header('Authorization')[0] ?? '', 7), self::INSTALLATION_SECRET), 'the administration API of the server, never the secret of the project');
            $put = $request->method() === 'PUT' ? $request : $put;
        }

        $this->assertNotNull($put);
        $this->assertArrayNotHasKey('jwt_secret', $put->data()['tenant']);
        $this->assertSame($kids, array_column($put->data()['tenant']['jwt_jwks']['keys'], 'kid'));

        preg_match('/(eyJ[\w-]+\.[\w-]+\.[\w-]+)/', $output, $match);
        $this->assertNotEmpty($match, 'the anon key is printed');
        $this->assertTrue(self::signedWith($match[1], self::SECRET_A));
        $this->assertSame(['role' => 'anon', 'ref' => $this->a->ref], array_intersect_key(self::claims($match[1]), ['role' => 0, 'ref' => 0]));
        $this->assertFalse(self::signedWith($match[1], self::INSTALLATION_SECRET));
    }

    public function test_the_anon_key_as_the_key_of_a_stock_client_is_answered_like_no_key_on_a_project_host(): void
    {
        $anon = $this->context()->run($this->project($this->a), fn (): string => app(PhoenixRealtime::class)->anonKey());
        $this->atHost(self::HOST_A);

        // Signed out, supabase-js sends its key as `apikey` and as the bearer.
        foreach (['/rest/v1/chat_messages?select=id', '/auth/v1/settings', '/storage/v1/bucket'] as $uri) {
            $bare = $this->getJson($uri)->status();
            $this->app['auth']->forgetGuards();
            $this->assertSame($bare, $this->getJson($uri, ['apikey' => $anon, 'Authorization' => 'Bearer '.$anon])->status(), $uri);
            $this->app['auth']->forgetGuards();
        }

        // A project that requires a key of its own refuses it, like no key: the doc gives the other way.
        config(['projects.api_keys.required' => true]);
        $this->getJson('/rest/v1/chat_messages?select=id', ['apikey' => $anon, 'Authorization' => 'Bearer '.$anon])
            ->assertUnauthorized()->assertJsonPath('code', 'api_key_required');
    }

    public function test_single_mode_is_the_listener_as_before(): void
    {
        config(['projects.mode' => 'single']);

        $this->assertSame(0, Artisan::call('projects:realtime-listen', ['--drain' => true]));
        $this->assertStringContainsString('change(s) broadcast', Artisan::output());

        Broadcast::connection()->broadcast(['private-user.7'], 'Something', []);
        $this->assertSame(['host' => 'realtime-dev.test', 'secret' => 'installation', 'topics' => ['private-user.7']], $this->sent()[0]);
    }
}
