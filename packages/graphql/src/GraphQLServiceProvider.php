<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL;

use GraphQL\Validator\Rules\DisableIntrospection;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Nuwave\Lighthouse\Events\RegisterDirectiveNamespaces;
use Nuwave\Lighthouse\Http\GraphQLController;
use Nuwave\Lighthouse\Http\Middleware\AcceptJson;
use Nuwave\Lighthouse\LighthouseServiceProvider;
use Nuwave\Lighthouse\Schema\AST\ASTCache;
use Nuwave\Lighthouse\Schema\Source\SchemaSourceProvider;
use SupabaseLaravel\GraphQL\Http\Middleware\AtomicMutations;
use SupabaseLaravel\GraphQL\Http\Middleware\FormatGraphQLErrors;
use SupabaseLaravel\GraphQL\Http\Middleware\PrepareGraphQL;
use SupabaseLaravel\GraphQL\Schema\SchemaGenerator;

/**
 * GraphQL API over the tables of the Data API (packages/rest), served by
 * nuwave/lighthouse. This provider owns Lighthouse's setup: the schema is
 * generated (no schema.graphql), Lighthouse's own /graphql route is
 * replaced by one that carries the Data API's middleware, and its limits
 * come from config/graphql.php.
 */
class GraphQLServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/graphql.php', 'graphql');

        // Lighthouse first, so that what follows overrides its defaults.
        $this->app->register(LighthouseServiceProvider::class);
        config(['lighthouse.route' => null]);

        $this->app->bind(SchemaSourceProvider::class, SchemaGenerator::class);
    }

    public function boot(Router $router, Dispatcher $events): void
    {
        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/graphql.php' => config_path('graphql.php')], 'graphql-config');
        }

        $this->configureLighthouse();

        $events->listen(RegisterDirectiveNamespaces::class, static fn (): string => __NAMESPACE__.'\\Directives');

        // A migration may add, drop or retype columns: the cached schema is stale.
        $events->listen(MigrationsEnded::class, function (): void {
            $this->app->make(ASTCache::class)->clear();
        });

        RateLimiter::for('graphql', fn (Request $request): Limit => Limit::perMinute(max(1, (int) config('graphql.rate_limit', 120)))
            ->by('graphql|'.($request->user()?->getAuthIdentifier() ?: 'guest|'.$request->ip())));

        if (config('graphql.enabled') && ! $this->app->routesAreCached()) {
            $this->registerRoute($router);
            $this->registerCors();
        }
    }

    /**
     * Lighthouse reads its own configuration: derive it from ours.
     */
    private function configureLighthouse(): void
    {
        config([
            'lighthouse.schema_cache.enable' => (bool) config('graphql.schema_cache.enable'),
            'lighthouse.schema_cache.path' => config('graphql.schema_cache.path') ?? base_path('bootstrap/cache/graphql-schema.php'),
            'lighthouse.security.max_query_depth' => max(0, (int) config('graphql.max_depth')),
            'lighthouse.security.max_query_complexity' => max(0, (int) config('graphql.max_complexity')),
            'lighthouse.security.disable_introspection' => config('graphql.introspection')
                ? DisableIntrospection::DISABLED
                : DisableIntrospection::ENABLED,
            // Arguments reach the Data API untouched, like a /rest/v1 body
            // (Lighthouse would trim strings and turn '' into null).
            'lighthouse.field_middleware' => [],
            // AtomicMutations and the Data API open the transactions.
            'lighthouse.transactional_mutations' => false,
        ]);
    }

    /**
     * POST /{path}. In order: error shape, the endpoint's own middleware,
     * the Data API's stack for public tables (optional authentication and
     * the application's gates), the verdict of its authenticated stack and
     * the schema (PrepareGraphQL), Row Level Security, then one transaction
     * for the request's writes.
     */
    private function registerRoute(Router $router): void
    {
        $router->post((string) config('graphql.path', 'graphql/v1'), GraphQLController::class)
            ->name('graphql')
            ->middleware([
                FormatGraphQLErrors::class,
                ...(array) config('graphql.middleware', []),
                AcceptJson::class,
                'throttle:graphql',
                ...(array) config('rest.public_middleware', []),
                PrepareGraphQL::class,
                ...(array) config('rest.rls_middleware', []),
                AtomicMutations::class,
            ]);
    }

    /**
     * Cross-origin SPA: the endpoint joins the CORS paths, as the other
     * packages do for their own routes.
     */
    private function registerCors(): void
    {
        $paths = (array) config('cors.paths', []);
        $path = trim((string) config('graphql.path', 'graphql/v1'), '/');

        if (! in_array($path, $paths, true) && ! in_array('graphql/*', $paths, true)) {
            config(['cors.paths' => array_merge($paths, [$path])]);
        }
    }
}
