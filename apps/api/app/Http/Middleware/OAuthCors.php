<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * CORS of the PUBLIC OAuth endpoints (token, revocation, registration,
 * discovery documents), which browser based clients (a web MCP client, an
 * SPA) call from any origin. They carry no cookie and no ambient credential,
 * so any origin is allowed and credentials are not. The consent endpoints
 * (session, CSRF) keep the strict CORS of the `api` paths.
 */
class OAuthCors
{
    private const HEADERS = [
        'Access-Control-Allow-Origin' => '*',
        'Access-Control-Allow-Methods' => 'GET, POST, OPTIONS',
        'Access-Control-Allow-Headers' => 'Content-Type, Authorization, MCP-Protocol-Version',
        'Access-Control-Max-Age' => '600',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $request->isMethod('OPTIONS') ? new Response('', 204) : $next($request);

        foreach (self::HEADERS as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }
}
