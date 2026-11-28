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
use SupabaseLaravel\Rest\Replica\ReadReplica;
use SupabaseLaravel\Rest\Support\StatementTimeout;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * What every operation on an exposed table shares: the table's own
 * middleware, the parsed query string and the preferences, one database
 * transaction on the model's connection (nested in the one of the `rls`
 * middleware) or on the read replica, hook responses and the
 * `Preference-Applied` header.
 */
class TablePipeline
{
    public function __construct(
        private readonly Container $container,
        private readonly GatewayFactory $gateways,
        private readonly QueryStringParser $parser,
        private readonly ReadReplica $replica,
    ) {}

    /**
     * @param  Closure(OrionGateway, RestQuery, Preferences): Response  $operation
     * @param  bool  $writes  false for an operation that is not a GET but changes nothing (an RPC that only reads): it runs on the primary without counting as a write of the caller
     */
    public function run(Request $request, ResourceDefinition $definition, Closure $operation, bool $writes = true): Response
    {
        return (new Pipeline($this->container))
            ->send($request)
            ->through($this->resolveMiddleware($definition->middleware))
            ->then(function (Request $request) use ($definition, $operation, $writes): Response {
                $query = $this->parser->parse((string) $request->server->get('QUERY_STRING', ''));
                $preferences = Preferences::fromRequest($request);

                try {
                    $response = $this->execute($request, $definition, fn (OrionGateway $gateway): Response => $operation($gateway, $query, $preferences), $writes);
                } catch (HookResponded $hook) {
                    if ($hook->response->getStatusCode() >= 400) {
                        throw $hook;
                    }

                    return $this->replica->describe($request, $hook->response);
                }

                if ($applied = $preferences->applied()) {
                    $response->headers->set('Preference-Applied', $applied);
                }

                return $this->replica->describe($request, $response);
            });
    }

    /**
     * One transaction on the model's connection or, for a safe read when
     * `rest.read_connection` allows it (see ReadReplica), on the replica
     * under the same security context. A replica that fails gives the read
     * back to the primary, once, with a fresh controller.
     *
     * @param  Closure(OrionGateway): Response  $operation
     */
    private function execute(Request $request, ResourceDefinition $definition, Closure $operation, bool $writes): Response
    {
        $gateway = $this->gateways->make($definition);
        $replica = $this->replica->connectionFor($request, $gateway->model(), $writes);

        if ($replica !== null) {
            $gateway->readFrom($replica);

            try {
                $response = $this->replica->run($replica, fn (): Response => $operation($gateway));
                $this->replica->ranOn($request, 'replica');

                return $response;
            } catch (HookResponded $hook) {
                throw $hook;
            } catch (Throwable $exception) {
                if (! $this->replica->failsOver($replica, $exception)) {
                    throw $exception;
                }
            }

            $gateway = $this->gateways->make($definition);
        }

        $this->replica->ranOn($request, 'primary');

        $connection = $gateway->model()->getConnection();

        return $connection->transaction(function () use ($connection, $operation, $gateway): Response {
            StatementTimeout::apply($connection);

            return $operation($gateway);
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
