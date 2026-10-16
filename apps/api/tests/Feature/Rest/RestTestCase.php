<?php

namespace Tests\Feature\Rest;

use App\Models\Category;
use App\Models\Country;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Orion\Http\Requests\Request as OrionRequest;
use Orion\Http\Resources\Resource as OrionResource;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use SupabaseLaravel\Rls\Facades\Rls;
use Tests\TestCase;

/**
 * Base of the /rest/v1 tests.
 *
 * On top of the app's config/rest.php it exposes `atlas`: the countries
 * table served by a model+policy entry (generated Orion controller), public
 * and filterable on every column, to exercise anonymous access and the
 * operators on nullable columns.
 */
abstract class RestTestCase extends TestCase
{
    use RefreshDatabase;

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../../bootstrap/app.php';

        // Before the providers boot: the package registers its routes (and the
        // public ones) from this config.
        $app->booting(function () use ($app): void {
            $app['config']->set('rest.resources.atlas', [
                'model' => Country::class,
                'policy' => GuestReadablePolicy::class,
                // No Form Request rules: database constraints answer.
                'request' => OrionRequest::class,
                // Plain model attributes (CountryResource translates the name).
                'resource' => OrionResource::class,
                'public' => true,
                'filterable' => ['country_code', 'country_name', 'dial_code', 'calling_code'],
                'sortable' => ['country_code', 'calling_code'],
            ]);
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'user'] as $name) {
            Role::findOrCreate($name, 'api');
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        // The fixture declares `atlas` public: give the anon role the matching
        // row policy (the application's countries policies are for
        // authenticated accounts only). Rolled back with the test transaction.
        Rls::policy('countries', 'atlas_select_anon')->for('select')->to('anon')->using('true')->create();
    }

    protected function makeUser(string $role = 'user', array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRole($role);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $user;
    }

    protected function actingAsUser(string $role = 'user'): User
    {
        $user = $this->makeUser($role);
        Sanctum::actingAs($user, ['*'], 'sanctum');

        return $user;
    }

    /**
     * @param  list<string>  $names
     */
    protected function categories(array $names): void
    {
        foreach ($names as $index => $name) {
            Category::create(['name' => $name, 'order' => $index + 1]);
        }
    }

    /**
     * Sends a request with the query string kept RAW (repeated keys and dots
     * in keys survive, as with php-fpm), which Request::create() would not do.
     *
     * @param  array<int|string, mixed>|null  $body
     * @param  array<string, string>  $headers
     */
    protected function rest(string $method, string $path, ?array $body = null, array $headers = []): TestResponse
    {
        [$uri, $query] = array_pad(explode('?', $path, 2), 2, '');

        $server = $this->transformHeadersToServerVars($headers + ['Accept' => 'application/json']);
        if ($body !== null) {
            $server['CONTENT_TYPE'] = 'application/json';
        }

        $request = Request::create('/rest/v1/'.$uri, $method, [], [], [], $server, $body === null ? null : (string) json_encode($body));
        $request->server->set('QUERY_STRING', $query);
        $request->server->set('REQUEST_URI', '/rest/v1/'.$uri.($query === '' ? '' : '?'.$query));

        $kernel = $this->app->make(HttpKernel::class);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return TestResponse::fromBaseResponse($response, $request);
    }

    /**
     * @return list<mixed>
     */
    protected function column(TestResponse $response, string $key): array
    {
        return array_column($response->json(), $key);
    }
}
