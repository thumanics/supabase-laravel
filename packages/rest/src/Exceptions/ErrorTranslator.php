<?php

namespace SupabaseLaravel\Rest\Exceptions;

use Carbon\Exceptions\InvalidFormatException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Session\TokenMismatchException;
use Illuminate\Validation\ValidationException;
use Orion\Exceptions\MaxNestedDepthExceededException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Turns whatever went wrong (exception or plain error response produced by a
 * middleware such as the OTP gate) into a PostgREST-shaped error.
 */
class ErrorTranslator
{
    public function fromThrowable(Throwable $exception, bool $authenticated): RestException
    {
        return match (true) {
            $exception instanceof RestException => $exception,
            $exception instanceof HookResponded => $this->fromResponse($exception->response),
            $exception instanceof AuthenticationException => $this->unauthenticated(),
            $exception instanceof AuthorizationException => new RestException(
                $authenticated ? 403 : 401,
                '42501',
                'permission denied',
                $exception->getMessage() ?: null,
            ),
            $exception instanceof ValidationException => new RestException(
                422,
                'PT422',
                $exception->getMessage(),
                (string) json_encode($exception->errors(), JSON_UNESCAPED_UNICODE),
            ),
            $exception instanceof ModelNotFoundException => new RestException(404, 'PT404', 'Row not found'),
            $exception instanceof MaxNestedDepthExceededException => RestException::parse(
                $exception->getMessage(),
                'Logical operators are nested deeper than orion.search.max_nested_depth allows.',
            ),
            $exception instanceof QueryException => $this->fromQueryException($exception),
            $exception instanceof TokenMismatchException => new RestException(419, 'PT419', 'CSRF token mismatch'),
            $exception instanceof InvalidFormatException => new RestException(400, '22007', 'invalid input syntax for type timestamp', $exception->getMessage()),
            $exception instanceof HttpExceptionInterface => new RestException(
                $exception->getStatusCode(),
                'PT'.$exception->getStatusCode(),
                $exception->getMessage() ?: (Response::$statusTexts[$exception->getStatusCode()] ?? 'Error'),
            ),
            default => new RestException(
                500,
                'XX000',
                config('app.debug') ? $exception->getMessage() : 'Internal server error',
            ),
        };
    }

    /**
     * An error response built without an exception (e.g. the OTP or
     * blocked-account middleware answering 403 directly).
     */
    public function fromResponse(Response $response): RestException
    {
        $status = $response->getStatusCode();
        $payload = $response instanceof JsonResponse
            ? json_decode((string) $response->getContent(), true)
            : null;
        $payload = is_array($payload) ? $payload : [];

        $message = is_string($payload['message'] ?? null)
            ? $payload['message']
            : (Response::$statusTexts[$status] ?? 'Error');
        unset($payload['message']);
        $details = $payload === [] ? null : (string) json_encode($payload, JSON_UNESCAPED_UNICODE);

        return match ($status) {
            401 => new RestException(401, 'PGRST302', $message, $details),
            403 => new RestException(403, '42501', $message, $details),
            default => new RestException($status, 'PT'.$status, $message, $details),
        };
    }

    /**
     * True when the response body already is a PostgREST error.
     */
    public function isRestError(Response $response): bool
    {
        if (! $response instanceof JsonResponse) {
            return false;
        }

        $payload = json_decode((string) $response->getContent(), true);

        return is_array($payload)
            && array_key_exists('code', $payload)
            && array_key_exists('hint', $payload)
            && array_key_exists('details', $payload);
    }

    private function unauthenticated(): RestException
    {
        return new RestException(401, 'PGRST302', 'Anonymous access is disabled', null, 'Sign in, then retry with the session cookie or a Bearer token.');
    }

    /**
     * SQLSTATE to HTTP status, after PostgREST's table.
     */
    private function fromQueryException(QueryException $exception): RestException
    {
        $sqlState = (string) ($exception->errorInfo[0] ?? $exception->getCode());
        $driverMessage = (string) ($exception->errorInfo[2] ?? $exception->getPrevious()?->getMessage() ?? '');

        $message = 'Database error';
        $details = null;
        foreach (preg_split('/\R/', $driverMessage) ?: [] as $line) {
            if (preg_match('/^\s*ERROR:\s+(.*)$/', $line, $match)) {
                $message = $match[1];
            } elseif (preg_match('/^\s*DETAIL:\s+(.*)$/', $line, $match)) {
                $details = $match[1];
            }
        }

        $status = match (true) {
            in_array($sqlState, ['23503', '23505'], true) => 409,
            $sqlState === '42501' => 403,
            in_array($sqlState, ['42P01', '42883'], true) => 404,
            $sqlState === '25006' => 405,
            $sqlState === '40001', str_starts_with($sqlState, '08'), str_starts_with($sqlState, '53') => 503,
            str_starts_with($sqlState, '22'), str_starts_with($sqlState, '23'), str_starts_with($sqlState, '42') => 400,
            default => 500,
        };

        return new RestException($status, $sqlState, $message, $details);
    }
}
