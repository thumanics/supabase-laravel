<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Http;

use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\MiddlewareNameResolver;
use Illuminate\Routing\Pipeline;
use Illuminate\Routing\Router;
use SupabaseLaravel\Rest\Exceptions\HookResponded;
use SupabaseLaravel\Rest\Orion\GatewayFactory;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Query\QueryStringParser;
use SupabaseLaravel\Rest\Query\RestQuery;
use SupabaseLaravel\Rest\Registry\ResourceDefinition;
use Symfony\Component\HttpFoundation\Response;

/**
 * What every operation on an exposed table shares: the table's own
 * middleware, the parsed query string and the preferences, one database
 * transaction on the model's connection (nested in the one of the `rls`
 * middleware), hook responses and the `Preference-Applied` header.
 */
class TablePipeline
{
    public function __construct(
        private readonly Container $container,
        private readonly GatewayFactory $gateways,
        private readonly QueryStringParser $parser,
    ) {}

    /**
     * @param  Closure(OrionGateway, RestQuery, Preferences): Response  $operation
     */
    public function run(Request $request, ResourceDefinition $definition, Closure $operation): Response
    {
        return (new Pipeline($this->container))
            ->send($request)
            ->through($this->resolveMiddleware($definition->middleware))
            ->then(function (Request $request) use ($definition, $operation): Response {
                $gateway = $this->gateways->make($definition);
                $query = $this->parser->parse((string) $request->server->get('QUERY_STRING', ''));
                $preferences = Preferences::fromRequest($request);

                try {
                    $response = $gateway->model()->getConnection()->transaction(
                        fn (): Response => $operation($gateway, $query, $preferences),
                    );
                } catch (HookResponded $hook) {
                    if ($hook->response->getStatusCode() >= 400) {
                        throw $hook;
                    }

                    return $hook->response;
                }

                if ($applied = $preferences->applied()) {
                    $response->headers->set('Preference-Applied', $applied);
                }

                return $response;
            });
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function resolveMiddleware(array $names): array
    {
        $router = $this->container->make(Router::class);
        $middleware = [];

        foreach ($names as $name) {
            foreach ((array) MiddlewareNameResolver::resolve($name, $router->getMiddleware(), $router->getMiddlewareGroups()) as $resolved) {
                $middleware[] = (string) $resolved;
            }
        }

        return $middleware;
    }
}
