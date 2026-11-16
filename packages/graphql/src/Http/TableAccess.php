<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Http;

use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\MiddlewareNameResolver;
use Illuminate\Routing\Router;
use SupabaseLaravel\GraphQL\Exceptions\GraphQLError;
use SupabaseLaravel\Rest\Exceptions\ErrorTranslator;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Registry\ResourceDefinition;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Which tables the caller may reach at all, decided by the Data API's own
 * middleware stacks.
 *
 * /rest/v1 routes a table marked `public` through `rest.public_middleware`
 * and every other table through `rest.auth_middleware`. One GraphQL request
 * may touch both kinds, so the endpoint itself carries the public stack and
 * the authenticated one is evaluated once per request (before Row Level
 * Security switches role, like on /rest/v1): its verdict is kept on the
 * request and checked by every field that reads or writes a table that is
 * not public.
 */
class TableAccess
{
    private const VERDICT = 'graphql.auth_verdict';

    public function __construct(
        private readonly Container $container,
        private readonly ErrorTranslator $translator,
    ) {}

    /**
     * Runs `rest.auth_middleware` for the caller and keeps the outcome.
     */
    public function evaluate(Request $request): void
    {
        try {
            $response = (new Pipeline($this->container))
                ->send($request)
                ->through($this->middleware((array) config('rest.auth_middleware', [])))
                ->then(fn (): Response => new Response);

            $verdict = $response instanceof Response && $response->getStatusCode() >= 400
                ? $this->translator->fromResponse($response)
                : true;
        } catch (Throwable $exception) {
            $this->container->make(ExceptionHandler::class)->report($exception);
            $verdict = $this->translator->fromThrowable($exception, $request->user() !== null);
        }

        $request->attributes->set(self::VERDICT, $verdict);
    }

    /**
     * @throws GraphQLError when the caller did not pass the middleware /rest/v1 puts in front of this table
     */
    public function authorize(Request $request, ResourceDefinition $definition): void
    {
        if ($definition->public) {
            return;
        }

        $verdict = $request->attributes->get(self::VERDICT);
        if ($verdict === true) {
            return;
        }

        // No verdict: the request did not come through the endpoint's middleware.
        throw new GraphQLError($verdict instanceof RestException
            ? $verdict
            : RestException::permissionDenied($definition->table, $request->user() !== null));
    }

    /**
     * @param  array<int, mixed>  $names
     * @return list<string>
     */
    private function middleware(array $names): array
    {
        $router = $this->container->make(Router::class);
        $middleware = [];

        foreach ($names as $name) {
            foreach ((array) MiddlewareNameResolver::resolve((string) $name, $router->getMiddleware(), $router->getMiddlewareGroups()) as $resolved) {
                $middleware[] = (string) $resolved;
            }
        }

        return $middleware;
    }
}
