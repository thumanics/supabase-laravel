<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\GraphQL\Exceptions\GraphQLError;
use SupabaseLaravel\Rest\Exceptions\ErrorTranslator;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Outermost middleware of the endpoint: an error answered before GraphQL
 * ran (authentication, blocked account, rate limit...) leaves in the
 * GraphQL shape `{"errors": [{"message", "extensions"}]}`, with the same
 * code and status as on /rest/v1. The response is rewritten in place so
 * its headers and cookies survive.
 */
class FormatGraphQLErrors
{
    public function __construct(private readonly ErrorTranslator $translator) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() < 400 || $this->isGraphQLError($response)) {
            return $response;
        }

        $exception = property_exists($response, 'exception') ? $response->exception : null;
        $error = $exception instanceof Throwable
            ? $this->translator->fromThrowable($exception, $request->user() !== null)
            : $this->translator->fromResponse($response);

        $payload = (string) json_encode([
            'errors' => [[
                'message' => $error->getMessage(),
                'extensions' => (new GraphQLError($error))->getExtensions(),
            ]],
        ], JSON_UNESCAPED_UNICODE);

        if ($response instanceof JsonResponse) {
            $response->setJson($payload);
        } else {
            $response->setContent($payload);
            $response->headers->set('Content-Type', 'application/json');
        }
        $response->setStatusCode($error->status);

        return $response;
    }

    private function isGraphQLError(Response $response): bool
    {
        $payload = json_decode((string) $response->getContent(), true);

        return is_array($payload) && is_array($payload['errors'] ?? null);
    }
}
