<?php

declare(strict_types=1);

namespace SupabaseLaravel\GraphQL\Http\Middleware;

use Closure;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Innermost middleware: one transaction per HTTP request on the default
 * connection, nested in the one of the `rls` middleware. A failed mutation
 * answers 200 with `errors`, which `rls` would commit: here every write of
 * the request is rolled back instead, like the single statement of a
 * PostgREST request, and `data` is removed so that no mutation appears to
 * have succeeded. Tables on another connection keep the per-field
 * transaction of the Data API.
 */
class AtomicMutations
{
    public const FAILED = 'graphql.mutation_failed';

    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    public function handle(Request $request, Closure $next): Response
    {
        $connection = $this->connections->connection();
        $connection->beginTransaction();

        try {
            $response = $next($request);
        } catch (Throwable $exception) {
            $connection->rollBack();

            throw $exception;
        }

        if ($request->attributes->get(self::FAILED) !== true && $response->getStatusCode() < 400) {
            $connection->commit();

            return $response;
        }

        $connection->rollBack();

        if ($response instanceof JsonResponse && $request->attributes->get(self::FAILED) === true) {
            $payload = $response->getData(true);
            if (is_array($payload)) {
                $response->setData(array_is_list($payload)
                    ? array_map(fn (mixed $result): mixed => is_array($result) ? self::withoutData($result) : $result, $payload)
                    : self::withoutData($payload));
            }
        }

        return $response;
    }

    /**
     * @param  array<int|string, mixed>  $result
     * @return array<int|string, mixed>
     */
    private static function withoutData(array $result): array
    {
        if (array_key_exists('data', $result)) {
            $result['data'] = null;
        }

        return $result;
    }
}
