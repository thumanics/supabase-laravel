<?php

declare(strict_types=1);

namespace SupabaseLaravel\Rest\Http\Controllers;

use Illuminate\Http\Request;
use SupabaseLaravel\Rest\Exceptions\RestException;
use SupabaseLaravel\Rest\Http\Preferences;
use SupabaseLaravel\Rest\Http\Profile;
use SupabaseLaravel\Rest\Http\TablePipeline;
use SupabaseLaravel\Rest\Orion\OrionGateway;
use SupabaseLaravel\Rest\Query\QueryStringParser;
use SupabaseLaravel\Rest\Query\RestQuery;
use SupabaseLaravel\Rest\Registry\ResourceRegistry;
use SupabaseLaravel\Rest\Rpc\FunctionCaller;
use SupabaseLaravel\Rest\Rpc\FunctionDefinition;
use SupabaseLaravel\Rest\Rpc\FunctionRegistry;
use SupabaseLaravel\Rest\Rpc\MatchArguments;
use SupabaseLaravel\Rest\Rpc\MatchTableFunction;
use Symfony\Component\HttpFoundation\Response;

/**
 * `/rest/v1/rpc/{function}`, PostgREST's RPC endpoint
 * (https://docs.postgrest.org/en/stable/references/api/functions.html):
 *
 *  - the SQL functions declared in `rest.functions`: `POST` with the
 *    arguments as a JSON object, `GET`/`HEAD` with the arguments in the
 *    query string for the ones declared stable or immutable;
 *  - the virtual `match_{table}` functions (`POST`): a similarity search
 *    on the vector column of an exposed table.
 *
 * A declared function wins over a virtual one of the same name. Any other
 * name answers 404 (PGRST202), like a function missing from PostgREST's
 * schema cache: the name in the URL only ever selects a declaration.
 */
class RpcController
{
    public const MATCH_PREFIX = 'match_';

    public function __construct(
        private readonly ResourceRegistry $registry,
        private readonly FunctionRegistry $functions,
        private readonly TablePipeline $pipeline,
        private readonly MatchTableFunction $match,
        private readonly FunctionCaller $caller,
        private readonly QueryStringParser $parser,
    ) {}

    public function __invoke(Request $request, string $function): Response
    {
        $profile = Profile::fromRequest($request);

        $declared = $this->functions->find($function);
        if ($declared !== null && $profile->serves($declared->schema)) {
            return $profile->describe($this->call($request, $declared, $profile->schema));
        }

        $table = str_starts_with($function, self::MATCH_PREFIX) ? substr($function, strlen(self::MATCH_PREFIX)) : '';
        $definition = $table === '' ? null : $this->registry->find($table);

        if ($definition === null || ! $profile->serves($definition->schema)) {
            throw RestException::functionNotFound($function, 'Only the functions declared in rest.functions and match_{table}, for the tables registered in config/rest.php, are served.', $profile->schema);
        }

        if ($request->isMethodSafe()) {
            throw RestException::functionVerb($function, "{$function} takes its arguments in a JSON body.");
        }

        $arguments = MatchArguments::fromBody($function, $this->body($request));

        return $profile->describe($this->pipeline->run(
            $request,
            $definition,
            fn (OrionGateway $gateway, RestQuery $query, Preferences $preferences): Response => ($this->match)($request, $gateway, $query, $preferences, $arguments),
            // A POST, so it stays on the primary; it changes nothing, so the
            // caller's next reads may still come from the replica.
            writes: false,
        ));
    }

    /**
     * A function of `rest.functions`. On GET the query string carries the
     * arguments next to `select=`, the filters, `order=`, `limit=` and
     * `offset=`: a key that names an argument is one.
     */
    private function call(Request $request, FunctionDefinition $function, string $schema): Response
    {
        $queryString = (string) $request->server->get('QUERY_STRING', '');
        $preferences = Preferences::fromRequest($request);
        $arguments = [];
        $singleObject = null;

        if ($request->isMethodSafe()) {
            if (! $function->isReadOnly()) {
                throw RestException::functionVerb($function->name, "{$function->name} is declared volatile: only stable and immutable functions answer GET.");
            }

            $rest = [];
            foreach ($this->parser->pairs($queryString) as [$key, $value]) {
                if (array_key_exists($key, $function->arguments)) {
                    $arguments[$key] = $value;
                } else {
                    $rest[] = rawurlencode($key).'='.rawurlencode($value);
                }
            }
            $queryString = implode('&', $rest);
        } elseif ($preferences->wantsSingleObjectParams()) {
            $singleObject = trim((string) $request->getContent());
            if ($singleObject === '' || ! is_array(json_decode($singleObject, true))) {
                throw RestException::invalidBody('Prefer: params=single-object expects a JSON object.');
            }
        } else {
            $arguments = $this->body($request);
        }

        if ($singleObject === null) {
            $arguments = $this->checked($function, $schema, $arguments);
        }

        return $this->caller->call($request, $function, $schema, $arguments, $singleObject, $this->parser->parse($queryString));
    }

    /**
     * The arguments must be the declared ones: an unknown name or a
     * missing required one is a function PostgREST would not find.
     *
     * @param  array<int|string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function checked(FunctionDefinition $function, string $schema, array $arguments): array
    {
        $sent = array_map('strval', array_keys($arguments));
        $isList = $arguments !== [] && array_is_list($arguments);

        if ($isList || array_diff($sent, array_keys($function->arguments)) !== [] || array_diff($function->required(), $sent) !== []) {
            $declared = [];
            foreach (array_keys($function->arguments) as $argument) {
                $declared[] = in_array($argument, $function->optional, true) ? "[{$argument}]" : $argument;
            }

            throw RestException::functionNotFound(
                $function->name.'('.($isList ? '' : implode(', ', $sent)).')',
                'Arguments: '.($declared === [] ? 'none' : implode(', ', $declared)).'.',
                $schema,
            );
        }

        /** @var array<string, mixed> $arguments */
        return $arguments;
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
