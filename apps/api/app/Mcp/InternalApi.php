<?php

declare(strict_types=1);

namespace App\Mcp;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use Throwable;

/**
 * Calls the application's own HTTP routes (Data API, storage) in process, with
 * the token of the caller: the whole stack of the route runs for real (token
 * scopes, table / bucket restrictions, RLS as the owner, policies), so a tool
 * can never reach further than the same call made over HTTP.
 */
class InternalApi
{
    public function __construct(private readonly Router $router) {}

    /**
     * @param  array<int|string, mixed>|null  $json
     * @param  array<string, string>  $headers  extra headers (e.g. Prefer)
     * @return array<string, mixed> the decoded JSON body (a list is wrapped under `rows`)
     *
     * @throws McpToolError when the route refuses or fails
     */
    public function call(McpContext $context, string $method, string $uri, ?array $json = null, array $headers = []): array
    {
        $server = [
            'HTTP_AUTHORIZATION' => 'Bearer '.$context->request->bearerToken(),
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => $context->request->ip() ?? '127.0.0.1',
            'HTTP_USER_AGENT' => (string) $context->request->userAgent(),
        ];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $sub = Request::create($uri, $method, [], [], [], $server, $json === null ? null : json_encode($json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if ($context->request->hasSession()) {
            $sub->setLaravelSession($context->request->session());
        }

        $app = app();
        $outer = $app->make('request');
        $app->instance('request', $sub);
        Facade::clearResolvedInstance('request');

        try {
            try {
                $response = $this->router->dispatch($sub);
            } catch (Throwable $exception) {
                report($exception);
                $response = $app->make(ExceptionHandler::class)->render($sub, $exception);
            }
        } finally {
            $app->instance('request', $outer);
            Facade::clearResolvedInstance('request');
        }

        $status = $response->getStatusCode();
        $decoded = json_decode((string) $response->getContent(), true);

        if ($status >= 500) {
            throw new McpToolError(__('mcp.tool_internal'), 'internal_error');
        }

        if ($status >= 400) {
            $message = is_array($decoded) && is_string($decoded['message'] ?? null) ? mb_substr($decoded['message'], 0, 300) : 'Refused.';
            $code = is_array($decoded) && is_string($decoded['error'] ?? $decoded['code'] ?? null) ? (string) ($decoded['error'] ?? $decoded['code']) : 'http_'.$status;

            throw new McpToolError($message, $code);
        }

        if (! is_array($decoded)) {
            return [];
        }

        return array_is_list($decoded) ? ['rows' => $decoded] : $decoded;
    }
}
