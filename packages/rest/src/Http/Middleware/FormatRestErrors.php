<?php

namespace SupabaseLaravel\Rest\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\ErrorTranslator;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Outermost /rest/v1 middleware: whatever answered with an error (an
 * exception rendered by the app's handler, or a middleware such as the OTP
 * gate returning 403 itself) leaves in the PostgREST shape
 * `{code, details, hint, message}`. The response object is rewritten in
 * place so cookies and headers set on the way out (session...) survive.
 */
class FormatRestErrors
{
    public function __construct(private readonly ErrorTranslator $translator) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() < 400 || $this->translator->isRestError($response)) {
            return $response;
        }

        $exception = property_exists($response, 'exception') ? $response->exception : null;
        $error = $exception instanceof Throwable
            ? $this->translator->fromThrowable($exception, $request->user() !== null)
            : $this->translator->fromResponse($response);

        $payload = (string) json_encode($error->toArray(), JSON_UNESCAPED_UNICODE);

        if ($response instanceof JsonResponse) {
            $response->setJson($payload);
        } else {
            $response->setContent($payload);
            $response->headers->set('Content-Type', 'application/json');
        }
        $response->setStatusCode($error->status);

        return $response;
    }
}
