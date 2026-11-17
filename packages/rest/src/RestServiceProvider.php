<?php

namespace SupabaseLaravel\Rest;

use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use SupabaseLaravel\Rest\Console\OpenApiCommand;
use SupabaseLaravel\Rest\Exceptions\ErrorTranslator;
use SupabaseLaravel\Rest\Http\Controllers\AdminTableController;
use SupabaseLaravel\Rest\Http\Controllers\OpenApiController;
use SupabaseLaravel\Rest\Http\Controllers\RestController;
use SupabaseLaravel\Rest\Http\Controllers\RpcController;
use SupabaseLaravel\Rest\Http\Middleware\FormatRestErrors;
use SupabaseLaravel\Rest\Http\Middleware\OptionalAuthentication;
use SupabaseLaravel\Rest\Orion\GatewayFactory;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use SupabaseLaravel\Rest\Replica\ReadReplica;
use SupabaseLaravel\Rest\Schema\DatabaseSchema;
use SupabaseLaravel\Rest\Support\SchemaInspector;

class RestServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/rest.php', 'rest');

        $this->app->singleton(ResourceRegistry::class, fn (): ResourceRegistry => new ResourceRegistry(
            (array) config('rest.resources', []),
        ));
        $this->app->singleton(SchemaInspector::class);
        $this->app->singleton(DatabaseSchema::class);
        $this->app->singleton(ErrorTranslator::class);
        $this->app->singleton(ReadReplica::class);
        $this->app->scoped(GatewayFactory::class);
    }

    public function boot(Router $router): void
    {
        $this->publishes([
            __DIR__.'/../config/rest.php' => config_path('rest.php'),
        ], 'rest-config');

        $router->aliasMiddleware('rest.errors', FormatRestErrors::class);
        $router->aliasMiddleware('rest.optional-auth', OptionalAuthentication::class);

        if ($this->app->runningInConsole()) {
            $this->commands([OpenApiCommand::class]);
        }

        if (config('rest.enabled') && ! $this->app->routesAreCached()) {
            $this->registerRoutes($router);
        }
    }

    /**
     * Public tables get their own routes (registered first, constrained to
     * their names) so they can skip authentication; every other name goes
     * through the authenticated routes and answers 404 when not exposed.
     */
    private function registerRoutes(Router $router): void
    {
        $publicTables = $this->app->make(ResourceRegistry::class)->publicTables();
        $rls = (array) config('rest.rls_middleware', []);

        $router->group([
            'prefix' => config('rest.prefix', 'rest/v1'),
            'middleware' => (array) config('rest.middleware', []),
            'as' => 'rest.',
        ], function (Router $router) use ($publicTables, $rls): void {
            // OpenAPI document (PostgREST's root endpoint). Optional
            // authentication, and no RLS: it reads information_schema as the
            // tables' owner, then keeps the tables the caller may list.
            $router->get('/', OpenApiController::class)
                ->middleware((array) config('rest.public_middleware', []))
                ->name('openapi');

            // Studio catalogue (administrators, AdminRequest). Registered
            // before the table routes and without RLS, like the OpenAPI
            // document: `admin/tables` has two segments and never matches
            // `{table}`, but a table named `admin` must not shadow it either.
            $router->group([
                'prefix' => 'admin',
                'middleware' => (array) config('rest.auth_middleware', []),
                'as' => 'admin.',
            ], function (Router $router): void {
                $router->get('tables', [AdminTableController::class, 'index'])->name('tables');
                $router->get('tables/{table}/policies', [AdminTableController::class, 'policies'])
                    ->where('table', '[A-Za-z_][A-Za-z0-9_]*')
                    ->name('tables.policies');
            });

            if ($publicTables !== []) {
                $router->group([
                    'middleware' => [...(array) config('rest.public_middleware', []), ...$rls],
                    'as' => 'public.',
                ], function (Router $router) use ($publicTables): void {
                    $pattern = implode('|', array_map(fn (string $table): string => preg_quote($table, '/'), $publicTables));
                    $this->rpcRoutes($router, 'publicFunction', RpcController::MATCH_PREFIX.'(?:'.$pattern.')');
                    $this->tableRoutes($router, 'publicTable', $pattern);
                });
            }

            $router->group([
                'middleware' => [...(array) config('rest.auth_middleware', []), ...$rls],
            ], function (Router $router): void {
                $this->rpcRoutes($router, 'function', '[A-Za-z_][A-Za-z0-9_]*');
                $this->tableRoutes($router, 'table', '[A-Za-z_][A-Za-z0-9_]*');
            });
        });
    }

    /**
     * `POST rpc/{function}` (the virtual `match_{table}` functions),
     * registered before the table routes: `rpc/x` has two segments and
     * never matches `{table}`, and PostgREST reserves the name as well.
     */
    private function rpcRoutes(Router $router, string $parameter, string $pattern): void
    {
        $router->post('rpc/{'.$parameter.'}', RpcController::class)->where($parameter, $pattern)->name('rpc');
    }

    private function tableRoutes(Router $router, string $parameter, string $pattern): void
    {
        $uri = '{'.$parameter.'}';

        $router->get($uri, [RestController::class, 'read'])->where($parameter, $pattern)->name('read');
        $router->post($uri, [RestController::class, 'insert'])->where($parameter, $pattern)->name('insert');
        $router->patch($uri, [RestController::class, 'update'])->where($parameter, $pattern)->name('update');
        $router->delete($uri, [RestController::class, 'delete'])->where($parameter, $pattern)->name('delete');
    }
}
