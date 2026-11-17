<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Http\Controllers;

use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Http\Preferences;
use SupabaseLaravel\Rest\Http\TablePipeline;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Query\RestQuery;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use SupabaseLaravel\Rest\Rpc\MatchArguments;
use SupabaseLaravel\Rest\Rpc\MatchTableFunction;
use Symfony\Component\HttpFoundation\Response;

/**
 * `POST /rest/v1/rpc/{function}`, PostgREST's RPC endpoint
 * (https://docs.postgrest.org/en/stable/references/api/functions.html),
 * limited to the virtual `match_{table}` functions: a similarity search on
 * the vector column of an exposed table. Any other name answers 404
 * (PGRST202), like a function missing from PostgREST's schema cache.
 */
class RpcController
{
    public const MATCH_PREFIX = 'match_';

    public function __construct(
        private readonly ResourceRegistry $registry,
        private readonly TablePipeline $pipeline,
        private readonly MatchTableFunction $match,
    ) {}

    public function __invoke(Request $request, string $function): Response
    {
        $table = str_starts_with($function, self::MATCH_PREFIX) ? substr($function, strlen(self::MATCH_PREFIX)) : '';
        $definition = $table === '' ? null : $this->registry->find($table);

        if ($definition === null) {
            throw RestException::functionNotFound($function, 'Only match_{table} is served, for the tables registered in config/rest.php.');
        }

        $arguments = MatchArguments::fromBody($function, $this->body($request));

        return $this->pipeline->run(
            $request,
            $definition,
            fn (OrionGateway $gateway, RestQuery $query, Preferences $preferences): Response => ($this->match)($request, $gateway, $query, $preferences, $arguments),
            // A POST, so it stays on the primary; it changes nothing, so the
            // caller's next reads may still come from the replica.
            writes: false,
        );
    }

    /**
     * @return array<int|string, mixed>
     */
    private function body(Request $request): array
    {
        $content = (string) $request->getContent();
        if (trim($content) === '') {
            return [];
        }

        $body = json_decode($content, true);
        if (! is_array($body)) {
            throw RestException::invalidBody(json_last_error() === JSON_ERROR_NONE ? 'Expected a JSON object of arguments.' : json_last_error_msg());
        }

        return $body;
    }
}
