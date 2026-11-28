<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Http;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Whether a request would get through the gates of the private table routes
 * (`rest.auth_middleware`: authentication, plus whatever the application
 * stacks there, e.g. a verified email, a non-blocked account, a validated
 * second factor).
 *
 * `GET /rest/v1/` sits on the public middleware (anonymous callers are
 * welcome) but must only describe the private tables to a caller their
 * routes would serve: a signed-in account still stopped by one of those
 * gates is an anonymous caller for the document, like PostgREST's
 * `follow-privileges` mode only lists what the request's role may access
 * (https://docs.postgrest.org/en/stable/references/api/openapi.html).
 *
 * The middleware run for real, in the order the router gives them, against
 * a destination that only records that it was reached: the answer can never
 * drift from what the private routes do. Middleware with side effects on a
 * passing request (rate limiters, for instance) count this probe too.
 *
 * A gate refuses by returning a response or by throwing an authentication,
 * authorization or HTTP exception: those make the caller anonymous for the
 * document. Anything else a gate throws fails the document request (500)
 * rather than degrading to the anonymous document.
 */
final class PrivateRouteGates
{
    public function __construct(
        private readonly Router $router,
        private readonly Container $container,
    ) {}

    /**
     * Without a user the gates decide too: they refuse an anonymous caller,
     * and may admit one the application vouches for (a service key).
     */
    public function pass(Request $request): bool
    {
        $middleware = $this->router->resolveMiddleware((array) config('rest.auth_middleware', []));

        $reached = false;
        try {
            (new Pipeline($this->container))
                ->send($request)
                ->through($middleware)
                ->then(function () use (&$reached): Response {
                    $reached = true;

                    return new Response;
                });
        } catch (AuthenticationException|AuthorizationException|HttpExceptionInterface) {
            // A gate that refuses by throwing instead of answering.
            return false;
        }

        return $reached;
    }
}
