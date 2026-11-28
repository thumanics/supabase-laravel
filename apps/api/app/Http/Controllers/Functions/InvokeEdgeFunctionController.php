<?php

declare(strict_types=1);

namespace App\Http\Controllers\Functions;

use App\Http\Controllers\Controller;
use App\Http\Middleware\VerifyProjectApiKey;
use App\Models\EdgeFunction;
use App\Services\EdgeFunctions\EdgeFunctionRelay;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /functions/v1/{name}[/{path}], any method: the Supabase Edge Functions
 * endpoint (supabase-js `functions.invoke`). The function must exist and be
 * ACTIVE (else 404 `function_not_found`); with `verify_jwt` (the default),
 * the caller is a user (session, access token) or presents a key of the
 * project (VerifyProjectApiKey verified it), else 401. A preflight (OPTIONS)
 * is never refused: the function answers CORS itself, as on Supabase. The
 * rest, headers and body included, goes to the runtime (EdgeFunctionRelay).
 * No runtime configured (FUNCTIONS_UPSTREAM): 404 `functions_disabled`.
 */
class InvokeEdgeFunctionController extends Controller
{
    public function __construct(private readonly EdgeFunctionRelay $relay) {}

    public function __invoke(Request $request, string $name): Response
    {
        if (! $this->relay->enabled()) {
            return self::refusal('functions_disabled', __('edge_functions.disabled'), 404);
        }

        $function = EdgeFunction::acceptsSlug($name) ? EdgeFunction::query()->where('slug', $name)->first() : null;

        if ($function === null || ! $function->isActive()) {
            return self::refusal('function_not_found', __('edge_functions.not_found'), 404);
        }

        if ($function->verify_jwt && ! $request->isMethod('OPTIONS') && $request->user() === null && VerifyProjectApiKey::keyOf($request) === null) {
            return self::refusal('unauthorized', __('edge_functions.unauthorized'), 401);
        }

        return $this->relay->forward($request, $function, $this->suffix($request, $name));
    }

    /**
     * An answer of the API, not of the function: `x-relay-error: true`, as
     * Supabase's relay (supabase-js reports a FunctionsRelayError).
     */
    public static function refusal(string $code, string $message, int $status): JsonResponse
    {
        return new JsonResponse(['message' => $message, 'code' => $code], $status, ['x-relay-error' => 'true']);
    }

    /**
     * What follows /functions/v1/{name} in the path, as the client wrote it.
     */
    private function suffix(Request $request, string $name): string
    {
        $path = $request->getPathInfo();
        $prefix = '/functions/v1/'.$name;
        $position = strpos($path, $prefix);

        return $position === false ? '' : substr($path, $position + strlen($prefix));
    }
}
