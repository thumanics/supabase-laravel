<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Models\Country;
use App\Models\Platform\PlatformProject;
use App\Models\Platform\ProjectApiKey;
use App\Models\User;
use App\Platform\ProjectApiKeys;
use App\Projects\ServiceRoleRoutes;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Orion\Http\Requests\Request as OrionRequest;
use Orion\Http\Resources\Resource as OrionResource;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Storage\Models\Bucket;
use Tests\Feature\Projects\Support\RefusingCountryPolicy;

/**
 * A project's secret key without a user is Supabase's `service_role` on the
 * data paths: it passes the user gates of /rest/v1, /graphql/v1 and
 * /storage/v1, every policy lets it through, and RLS is bypassed. Besides
 * the administration of the accounts (ProjectServiceRoleAdminTest), nowhere
 * else: Studio, the application's own /api routes and the rest of /auth/v1
 * still want a user, and a user next to the key is still the user.
 *
 * `vault` is a private /rest/v1 table (countries) whose Laravel policy
 * refuses everybody and whose row policies only serve `authenticated`.
 */
class ProjectServiceRoleTest extends ProjectsTestCase
{
    private const HOST = 'a.projects.test';

    private const BUCKET = 'service-private';

    private PlatformProject $project;

    private string $secret;

    private string $publishable;

    private string $root;

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../../bootstrap/app.php';

        $app->booting(function () use ($app): void {
            $app['config']->set('rest.resources.vault', [
                'model' => Country::class,
                'policy' => RefusingCountryPolicy::class,
                'request' => OrionRequest::class,
                'resource' => OrionResource::class,
                'filterable' => ['country_code'],
                'sortable' => ['country_code'],
            ]);
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = storage_path('framework/testing/service-role-'.bin2hex(random_bytes(6)));
        config([
            'projects.storage_base_root' => $this->root,
            'filesystems.disks.'.config('supabase-storage.disk') => ['driver' => 'local', 'root' => $this->root.DIRECTORY_SEPARATOR.'objects', 'throw' => true],
        ]);

        Role::findOrCreate('user', 'api');
        Role::findOrCreate('admin', 'api');
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->installPlatform();
        config(['projects.mode' => 'registry']);
        $this->project = $this->registerProject('a', self::HOST);

        [, $this->publishable] = app(ProjectApiKeys::class)->create($this->project->id, ProjectApiKey::PUBLISHABLE, 'web');
        [, $this->secret] = app(ProjectApiKeys::class)->create($this->project->id, ProjectApiKey::SECRET, 'server');

        Country::create(['country_code' => 'CI', 'country_name' => 'Ivory Coast', 'image_url' => 'ci.png', 'dial_code' => '+225']);

        DB::table('storage_buckets')->insert(['id' => self::BUCKET, 'name' => self::BUCKET, 'public' => false, 'created_at' => now(), 'updated_at' => now()]);
    }

    protected function tearDown(): void
    {
        Storage::forgetDisk((string) config('supabase-storage.disk'));
        (new Filesystem)->deleteDirectory($this->root);

        parent::tearDown();
    }

    public function test_the_secret_key_reads_and_writes_a_private_table_its_policy_hides(): void
    {
        $this->send('GET', '/rest/v1/vault?select=country_code&order=country_code', ['apikey' => $this->secret])
            ->assertOk()
            ->assertExactJson([['country_code' => 'CI']]);

        $this->send('POST', '/rest/v1/vault', ['apikey' => $this->secret, 'Authorization' => 'Bearer '.$this->secret, 'Prefer' => 'return=representation'], [
            'country_code' => 'SN', 'country_name' => 'Senegal', 'image_url' => 'sn.png', 'dial_code' => '+221',
        ])->assertCreated()->assertJsonPath('0.country_code', 'SN');

        $this->send('PATCH', '/rest/v1/vault?country_code=eq.SN', ['apikey' => $this->secret], ['country_name' => 'Sénégal'])->assertSuccessful();
        $this->assertSame('Sénégal', Country::query()->where('country_code', 'SN')->value('country_name'));

        $this->send('DELETE', '/rest/v1/vault?country_code=eq.SN', ['apikey' => $this->secret])->assertSuccessful();
        $this->assertFalse(Country::query()->where('country_code', 'SN')->exists());

        // The OpenAPI document describes the private table to the service.
        $this->assertArrayHasKey('/vault', (array) $this->send('GET', '/rest/v1/', ['apikey' => $this->secret])->assertOk()->json('paths'));
    }

    public function test_the_secret_key_reads_a_private_table_through_graphql(): void
    {
        $this->send('POST', '/graphql/v1', ['apikey' => $this->secret], ['query' => '{ vaultCollection { nodes { country_code } } }'])
            ->assertOk()
            ->assertJsonPath('data.vaultCollection.nodes', [['country_code' => 'CI']]);
    }

    public function test_without_the_secret_key_the_private_table_stays_closed(): void
    {
        foreach ([[], ['apikey' => $this->publishable]] as $headers) {
            $this->send('GET', '/rest/v1/vault', $headers)->assertUnauthorized();
            $this->send('POST', '/rest/v1/vault', $headers, ['country_code' => 'SN'])->assertUnauthorized();
            $this->send('GET', '/storage/v1/bucket', $headers)->assertUnauthorized();
        }

        $this->assertNull($this->send('POST', '/graphql/v1', ['apikey' => $this->publishable], ['query' => '{ vaultCollection { nodes { country_code } } }'])
            ->json('data.vaultCollection'));
    }

    public function test_the_secret_key_uploads_and_downloads_in_a_private_bucket(): void
    {
        $this->raw('POST', '/storage/v1/object/'.self::BUCKET.'/reports/q3.txt', 'quarterly figures')->assertOk();

        $object = DB::table('storage_objects')->where('bucket_id', self::BUCKET)->where('name', 'reports/q3.txt')->first();
        $this->assertNotNull($object);
        $this->assertNull($object->owner_id, 'the service owns nothing, as in Supabase');

        $this->assertSame('quarterly figures', $this->raw('GET', '/storage/v1/object/'.self::BUCKET.'/reports/q3.txt')->assertOk()->streamedContent());
        $this->assertSame('quarterly figures', $this->raw('GET', '/storage/v1/object/authenticated/'.self::BUCKET.'/reports/q3.txt')->assertOk()->streamedContent());

        $this->send('POST', '/storage/v1/object/list/'.self::BUCKET, ['apikey' => $this->secret], ['prefix' => 'reports'])
            ->assertOk()
            ->assertJsonPath('0.name', 'q3.txt');

        // Overwrite (upsert), then delete.
        $this->raw('POST', '/storage/v1/object/'.self::BUCKET.'/reports/q3.txt', 'revised', ['x-upsert' => 'true'])->assertOk();
        $this->assertSame('revised', $this->raw('GET', '/storage/v1/object/'.self::BUCKET.'/reports/q3.txt')->streamedContent());
        $this->send('DELETE', '/storage/v1/object/'.self::BUCKET.'/reports/q3.txt', ['apikey' => $this->secret])->assertOk();
        $this->assertFalse(DB::table('storage_objects')->where('bucket_id', self::BUCKET)->exists());
    }

    public function test_the_secret_key_manages_buckets_and_signs_upload_urls(): void
    {
        $this->send('POST', '/storage/v1/bucket', ['apikey' => $this->secret], ['name' => 'service-made'])->assertOk();
        $this->assertNull(Bucket::query()->findOrFail('service-made')->owner_id);

        $signed = $this->send('POST', '/storage/v1/object/upload/sign/'.self::BUCKET.'/inbox/a.txt', ['apikey' => $this->secret])->assertOk();

        // The signed URL is used without any key, as a browser would.
        $this->app['auth']->forgetGuards();
        $this->atHost(self::HOST)->call('PUT', '/storage/v1/object/upload/sign/'.self::BUCKET.'/inbox/a.txt?token='.$signed->json('token'), [], [], [], ['CONTENT_TYPE' => 'text/plain'], 'from a signed url')
            ->assertOk();

        $this->assertSame('from a signed url', $this->raw('GET', '/storage/v1/object/'.self::BUCKET.'/inbox/a.txt')->assertOk()->streamedContent());
    }

    public function test_the_secret_key_does_not_reach_studio_nor_the_application_routes(): void
    {
        foreach ([['GET', '/api/users'], ['GET', '/api/studio/api-keys'], ['POST', '/api/studio/sql'], ['GET', '/auth/v1/user'], ['GET', '/auth/v1/admin/settings'], ['GET', '/auth/v1/admin/sso/providers'], ['GET', '/rest/v1/admin/tables'], ['GET', '/storage/v1/admin/policies']] as [$method, $uri]) {
            $status = $this->send($method, $uri, ['apikey' => $this->secret])->getStatusCode();

            $this->assertContains($status, [401, 403], "{$method} {$uri} answered {$status}");
        }
    }

    public function test_a_user_next_to_the_key_still_meets_the_user_gates(): void
    {
        $unverified = User::factory()->create(['email_verified_at' => null, 'otp_enabled' => false]);
        $unverified->assignRole('user');

        // The e-mail gate still stops an account that has not verified it.
        Sanctum::actingAs($unverified, ['*'], 'sanctum');
        $this->atHost(self::HOST)->getJson('/rest/v1/vault', ['apikey' => $this->secret])
            ->assertStatus(400)
            ->assertJsonPath('details', '{"email_verified":false}');

        $verified = User::factory()->create(['email_verified_at' => now(), 'otp_enabled' => false]);
        $verified->assignRole('user');

        // A user wins over the key: the policy (refusing) decides for them.
        Sanctum::actingAs($verified, ['*'], 'sanctum');
        $this->atHost(self::HOST)->getJson('/rest/v1/vault', ['apikey' => $this->secret])->assertForbidden();
    }

    public function test_only_the_data_routes_admit_the_service(): void
    {
        $admitted = [];

        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if (ServiceRoleRoutes::admitsRoute($route)) {
                $admitted[] = $route->uri();
            }
        }

        $this->assertNotEmpty($admitted);

        foreach ($admitted as $uri) {
            $this->assertMatchesRegularExpression('#^(rest/v1|graphql/v1|storage/v1/(?!admin/|s3)|auth/v1/admin/(users|generate_link|invite)(/|$))#', $uri);
        }

        $this->assertContains('rest/v1/{table}', $admitted);
        $this->assertContains('graphql/v1', $admitted);
        $this->assertContains('storage/v1/object/{bucket}/{path}', $admitted);
        // The GoTrue administration of the accounts (ProjectServiceRoleAdminTest).
        $this->assertContains('auth/v1/admin/users', $admitted);
        $this->assertContains('auth/v1/admin/generate_link', $admitted);
        $this->assertNotContains('auth/v1/admin/settings', $admitted);
        $this->assertNotContains('auth/v1/admin/sso/providers', $admitted);
    }

    /**
     * @param  array<string, string>  $headers
     * @param  array<string, mixed>  $data
     */
    private function send(string $method, string $uri, array $headers = [], array $data = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->atHost(self::HOST)->json($method, $uri, $data, $headers);
    }

    /**
     * A raw call with the secret key (an object body, a streamed download).
     *
     * @param  array<string, string>  $headers
     */
    private function raw(string $method, string $uri, ?string $body = null, array $headers = []): TestResponse
    {
        $this->app['auth']->forgetGuards();

        $server = ['HTTP_APIKEY' => $this->secret, 'CONTENT_TYPE' => 'text/plain'];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return $this->atHost(self::HOST)->call($method, $uri, [], [], [], $server, $body);
    }
}
