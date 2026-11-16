<?php

declare(strict_types=1);

namespace Tests\Feature\GraphQL;

use App\Models\Category;
use App\Models\Country;
use App\Models\Menu;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Illuminate\Testing\TestResponse;
use Orion\Http\Requests\Request as OrionRequest;
use Orion\Http\Resources\Resource as OrionResource;
use Tests\Feature\Rest\GuestReadablePolicy;
use Tests\Feature\Rest\PermissiveUserPolicy;
use Tests\Feature\Rest\RestTestCase;

/**
 * Base of the /graphql/v1 tests.
 *
 * On top of the application's config/rest.php and of the public `atlas`
 * table of RestTestCase, it exposes `directory`: the users table behind an
 * Orion policy that allows everything, so only the PostgreSQL policies
 * decide which rows a caller reads or writes (as in
 * RestRowLevelSecurityTest).
 */
abstract class GraphQLTestCase extends RestTestCase
{
    /** @var array<string, mixed> configuration set before the providers boot */
    protected array $bootConfig = [];

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../../../bootstrap/app.php';
        $app->booting(function () use ($app): void {
            $app['config']->set('rest.resources.atlas', $this->atlas());
            $app['config']->set('rest.resources.directory', [
                'model' => User::class,
                'policy' => PermissiveUserPolicy::class,
                'request' => OrionRequest::class,
                'resource' => OrionResource::class,
                'filterable' => ['id', 'email', 'first_name'],
                'sortable' => ['id'],
            ]);
            foreach ($this->bootConfig as $key => $value) {
                $app['config']->set($key, $value);
            }
        });
        $app->make(ConsoleKernel::class)->bootstrap();

        return $app;
    }

    /**
     * @param  array<string, mixed>  $variables
     */
    protected function graphql(string $query, array $variables = []): TestResponse
    {
        return $this->postJson('/graphql/v1', array_filter(['query' => $query, 'variables' => $variables]));
    }

    /**
     * Runs a query that must succeed and returns its `data`.
     *
     * @param  array<string, mixed>  $variables
     * @return array<string, mixed>
     */
    protected function data(string $query, array $variables = []): array
    {
        $response = $this->graphql($query, $variables)->assertOk();
        $this->assertNull($response->json('errors'), (string) json_encode($response->json('errors')));

        return $response->json('data');
    }

    /**
     * Names of the fields of a type, through introspection.
     *
     * @return list<string>
     */
    protected function fieldsOf(string $type): array
    {
        $data = $this->data('query ($type: String!) { __type(name: $type) { fields { name } inputFields { name } } }', ['type' => $type]);

        return array_column($data['__type']['fields'] ?? $data['__type']['inputFields'] ?? [], 'name');
    }

    protected function menu(string $name, string $category): Menu
    {
        return Menu::create([
            'name' => $name, 'icon' => 'home', 'color' => 'blue', 'route' => '/'.strtolower($name),
            'roles' => ['admin'], 'category_id' => Category::where('name', $category)->value('id'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function atlas(): array
    {
        return [
            'model' => Country::class,
            'policy' => GuestReadablePolicy::class,
            'request' => OrionRequest::class,
            'resource' => OrionResource::class,
            'public' => true,
            'filterable' => ['country_code', 'country_name', 'dial_code', 'calling_code'],
            'sortable' => ['country_code', 'calling_code'],
        ];
    }
}
