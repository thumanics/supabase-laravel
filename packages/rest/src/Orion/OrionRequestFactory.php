<?php

namespace SupabaseLaravel\Rest\Orion;

use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\Route;
use Orion\Http\Requests\Request as OrionRequest;

/**
 * Builds the request an Orion controller action expects: an instance of the
 * controller's Form Request, bound to a route whose action method is the
 * Orion action (Orion and the Form Requests branch on it), carrying the
 * translated parameters as input, the caller's user and session, and
 * validated like the container would do for a routed action.
 *
 * The PostgREST query string is NOT forwarded: controllers that read raw
 * query parameters must not see `col=eq.value`.
 */
class OrionRequestFactory
{
    private const CONTENT_HEADERS = ['CONTENT_TYPE', 'HTTP_CONTENT_TYPE', 'CONTENT_LENGTH', 'HTTP_CONTENT_LENGTH', 'QUERY_STRING'];

    public function __construct(private readonly Container $container) {}

    /**
     * @param  'search'|'store'|'update'|'destroy'  $action
     * @param  array<string, mixed>  $input
     */
    public function make(Request $base, OrionGateway $gateway, string $action, string $method, array $input = [], int|string|null $key = null): OrionRequest
    {
        $class = $gateway->requestClass();

        // Like the container does for a routed Form Request: build the
        // instance (some override the constructor), then fill it from a request.
        $plain = Request::create($base->getPathInfo(), $method, $input, $base->cookies->all(), [], $this->server($base));
        $this->share($base, $plain);

        /** @var OrionRequest $request */
        $request = $class::createFrom($plain, $this->container->build($class));

        $controllerAction = get_class($gateway->controller()).'@'.$action;
        $route = new Route([$method], $base->route()?->uri() ?? 'rest/v1/{table}', [
            'uses' => $controllerAction,
            'controller' => $controllerAction,
        ]);
        $route->bind($request);
        if ($key !== null) {
            $route->setParameter($gateway->definition->routeParameter, $key);
        }
        $request->setRouteResolver(fn (): Route => $route);

        $request->setContainer($this->container)->setRedirector($this->container->make(Redirector::class));
        $request->validateResolved();

        return $request;
    }

    /**
     * A side-effect free GET request for resources' toArray(): resources that
     * branch on the HTTP method (wrapping writes in `{message, data}`)
     * produce their plain row representation.
     */
    public function forSerialization(Request $base): Request
    {
        $request = Request::create($base->getPathInfo(), 'GET', [], $base->cookies->all(), [], $this->server($base));
        $this->share($base, $request);
        $request->setRouteResolver(fn (): null => null);

        return $request;
    }

    private function share(Request $base, Request $request): void
    {
        $request->setUserResolver($base->getUserResolver());
        if ($base->hasSession()) {
            $request->setLaravelSession($base->session());
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function server(Request $base): array
    {
        return array_diff_key($base->server->all(), array_flip(self::CONTENT_HEADERS));
    }
}
