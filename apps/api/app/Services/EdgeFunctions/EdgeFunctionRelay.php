<?php

declare(strict_types=1);

namespace App\Services\EdgeFunctions;

use App\Http\Controllers\Functions\InvokeEdgeFunctionController;
use App\Models\EdgeFunction;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response as ClientResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Talks to the edge runtime (config functions.upstream): relays a request
 * of /functions/v1/{name} as it came (method, query, headers, body streamed
 * both ways, status), and runs the test call of the Studio.
 *
 * What the runtime receives besides the request: `x-sl-relay` (the shared
 * secret, when configured), `x-sl-function-dir` (where the code is, relative
 * to /home/deno/functions), `x-sl-function-version` (the checksum: a new one
 * makes the router start a new worker), `x-sl-entrypoint` and
 * `x-sl-verify-jwt: false` (the API already decided). The router takes them
 * off before the function sees the request. Never forwarded: the cookies,
 * the CSRF token, Host, Content-Length, the hop-by-hop headers and any
 * `x-sl-*` header the client sent. A project key that VerifyProjectApiKey
 * took off `Authorization` goes back there (what supabase-js sends).
 * `Set-Cookie` of a function never reaches the client: the API's host
 * carries the session cookie.
 */
class EdgeFunctionRelay
{
    /** @var list<string> */
    private const HOP_BY_HOP = ['connection', 'keep-alive', 'proxy-authenticate', 'proxy-authorization', 'proxy-connection', 'te', 'trailer', 'trailers', 'transfer-encoding', 'upgrade'];

    /** @var list<string> */
    private const NOT_FORWARDED = ['host', 'cookie', 'content-length', 'x-xsrf-token', 'x-csrf-token', 'expect'];

    /** @var list<string> */
    private const NOT_RETURNED = ['content-length', 'set-cookie'];

    public function __construct(private readonly EdgeFunctionStore $store) {}

    public function enabled(): bool
    {
        return (string) config('functions.upstream') !== '';
    }

    /**
     * Relays the request to the function and streams its answer back.
     */
    public function forward(Request $request, EdgeFunction $function, string $suffix): Response
    {
        if (($refusal = $this->misconfigured($function)) !== null) {
            return $refusal;
        }
        if (! self::safeSuffix($suffix)) {
            return InvokeEdgeFunctionController::refusal('invalid_path', __('edge_functions.invalid_path'), 400);
        }

        $method = strtoupper($request->getMethod());
        $headers = $this->clientHeaders($request);
        $options = [];
        $raw = null;
        $parts = false;

        if (! in_array($method, ['GET', 'HEAD'], true)) {
            // PHP parsed a multipart body itself (php://input is then empty): the parts are sent again.
            $parts = str_starts_with(strtolower($headers['content-type'] ?? ''), 'multipart/form-data')
                && ($request->files->count() > 0 || $request->request->count() > 0);
            if (! $parts) {
                $content = $request->getContent(true);
                $raw = is_resource($content) ? Utils::streamFor($content) : Utils::streamFor((string) $content);
            }
        }

        $type = $headers['content-type'] ?? null;
        if ($parts || $raw !== null) {
            unset($headers['content-type']);
        }

        if ($parts) {
            [$pending, $options] = $this->multipart($this->pending($function, $headers), $request);
        } else {
            $pending = $this->pending($function, $headers);
            // php://input has no known size: the headers say whether a body came.
            $announced = (int) $request->headers->get('Content-Length', '0') > 0 || $request->headers->has('Transfer-Encoding');
            if ($raw !== null && ($type !== null || $announced || (int) $raw->getSize() > 0)) {
                $pending = $pending->withBody($raw, $type ?? 'application/octet-stream');
            }
        }
        $pending = $pending->withOptions(['stream' => true]);

        try {
            $response = $pending->send($method, $this->url($function, $suffix, (string) $request->server('QUERY_STRING', '')), $options);
        } catch (ConnectionException $exception) {
            return $this->unreachable($exception);
        }

        $body = $response->toPsrResponse()->getBody();

        return new StreamedResponse(static function () use ($body): void {
            while (! $body->eof()) {
                echo $body->read(8192);
                if (ob_get_level() > 0) {
                    @ob_flush();
                }
                flush();
            }
        }, $response->status(), $this->responseHeaders($response));
    }

    /**
     * The test call of the Studio: the answer read in full (up to
     * functions.invoke_preview_bytes), with its status, headers and duration.
     *
     * @param  array<string, string>  $headers
     * @return array{status: int, headers: array<string, string>, body: string, truncated: bool, duration_ms: int}|array{error: string, status: int}
     */
    public function invoke(EdgeFunction $function, string $method, string $suffix, array $headers, ?string $body): array
    {
        if (($refusal = $this->misconfigured($function)) !== null) {
            return ['error' => 'functions_relay_secret_required', 'status' => $refusal->getStatusCode()];
        }
        if (! self::safeSuffix(explode('?', $suffix, 2)[0])) {
            return ['error' => 'invalid_path', 'status' => 400];
        }

        $clean = [];
        foreach ($headers as $name => $value) {
            $lower = strtolower($name);
            if (! in_array($lower, [...self::HOP_BY_HOP, ...self::NOT_FORWARDED], true) && ! str_starts_with($lower, 'x-sl-')) {
                $clean[$lower] = $value;
            }
        }

        [$path, $query] = array_pad(explode('?', $suffix, 2), 2, '');
        $type = $clean['content-type'] ?? 'application/json';
        $withBody = $body !== null && $body !== '' && ! in_array($method, ['GET', 'HEAD'], true);
        if ($withBody) {
            unset($clean['content-type']);
        }
        $pending = $this->pending($function, $clean);
        if ($withBody) {
            $pending = $pending->withBody((string) $body, $type);
        }

        $started = hrtime(true);
        try {
            $response = $pending->send($method, $this->url($function, $path, $query));
        } catch (ConnectionException $exception) {
            $refusal = $this->unreachable($exception);

            return ['error' => (string) ($refusal->getData(true)['code'] ?? 'functions_unreachable'), 'status' => $refusal->getStatusCode()];
        }

        $limit = max(1024, (int) config('functions.invoke_preview_bytes', 65536));
        $text = $response->body();

        return [
            'status' => $response->status(),
            'headers' => $this->responseHeaders($response),
            'body' => mb_convert_encoding(substr($text, 0, $limit), 'UTF-8', 'UTF-8'),
            'truncated' => strlen($text) > $limit,
            'duration_ms' => (int) round((hrtime(true) - $started) / 1e6),
        ];
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function pending(EdgeFunction $function, array $headers): PendingRequest
    {
        $relay = [
            'x-sl-function-dir' => $this->store->directoryKey($function->slug),
            'x-sl-function-slug' => $function->slug,
            'x-sl-function-version' => $function->checksum,
            'x-sl-entrypoint' => $function->entrypoint,
            'x-sl-verify-jwt' => 'false',
        ];
        $secret = (string) config('functions.relay_secret', '');
        if ($secret !== '') {
            $relay['x-sl-relay'] = $secret;
        }

        return Http::withHeaders($headers + $relay)
            ->withOptions(['allow_redirects' => false, 'decode_content' => false, 'http_errors' => false])
            ->connectTimeout(max(1, (int) config('functions.connect_timeout', 5)))
            ->timeout(max(1, (int) config('functions.timeout', 150)));
    }

    /**
     * Whether what follows the name of the function may go to the runtime:
     * no `.` or `..` segment, whatever its encoding (`%2e%2e`, `%2E.`, a
     * double encoding, an encoded `/` or `\` inside a segment), so that the
     * path never names another function than the one the API checked.
     */
    public static function safeSuffix(string $suffix): bool
    {
        if (preg_match('/[\x00-\x1f\x7f]/', $suffix) === 1) {
            return false;
        }

        $decoded = $suffix;
        for ($round = 0; $round < 4; $round++) {
            $next = rawurldecode($decoded);
            if ($next === $decoded) {
                break;
            }
            $decoded = $next;
        }

        if (preg_match('/[\x00-\x1f\x7f]/', $decoded) === 1 || (str_contains($decoded, '%') && rawurldecode($decoded) !== $decoded)) {
            return false;
        }

        foreach (preg_split('#[/\\\\]#', $decoded) ?: [] as $segment) {
            if ($segment === '.' || $segment === '..') {
                return false;
            }
        }

        return true;
    }

    private function url(EdgeFunction $function, string $suffix, string $query): string
    {
        $suffix = preg_replace('/[\x00-\x20\x7f]/', '', $suffix) ?? '';
        $suffix = $suffix === '' ? '' : '/'.ltrim($suffix, '/');
        $query = preg_replace('/[\x00-\x20\x7f#]/', '', $query) ?? '';

        return rtrim((string) config('functions.upstream'), '/').'/'.rawurlencode($function->slug).$suffix.($query !== '' ? '?'.$query : '');
    }

    /**
     * The headers of the client that go to the function.
     *
     * @return array<string, string>
     */
    private function clientHeaders(Request $request): array
    {
        $listed = array_map('trim', explode(',', strtolower((string) $request->headers->get('Connection', ''))));
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            $name = strtolower((string) $name);
            if (in_array($name, [...self::HOP_BY_HOP, ...self::NOT_FORWARDED, ...$listed], true) || str_starts_with($name, 'x-sl-')) {
                continue;
            }
            $headers[$name] = implode(', ', array_map('strval', $values));
        }

        if (! isset($headers['authorization']) && isset($headers['apikey']) && $headers['apikey'] !== '') {
            $headers['authorization'] = 'Bearer '.$headers['apikey'];
        }

        $headers['x-forwarded-for'] = trim(($headers['x-forwarded-for'] ?? '') !== '' ? $headers['x-forwarded-for'].', '.$request->ip() : (string) $request->ip(), ', ');
        $headers['x-forwarded-host'] = $request->getHost();
        $headers['x-forwarded-proto'] = $request->getScheme();

        return $headers;
    }

    /**
     * @return array{0: PendingRequest, 1: array<string, mixed>}
     */
    private function multipart(PendingRequest $pending, Request $request): array
    {
        $pending = $pending->asMultipart();
        $fields = [];

        foreach ($this->flatten($request->request->all()) as $name => $value) {
            $fields[] = ['name' => $name, 'contents' => $value];
        }
        foreach ($this->flattenFiles($request->files->all()) as $name => $file) {
            $handle = fopen($file->getRealPath(), 'r');
            if ($handle !== false) {
                $fields[] = ['name' => $name, 'contents' => $handle, 'filename' => $file->getClientOriginalName(), 'headers' => ['Content-Type' => $file->getClientMimeType()]];
            }
        }

        return [$pending, ['multipart' => $fields]];
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return array<string, string>
     */
    private function flatten(array $values, string $prefix = ''): array
    {
        $flat = [];
        foreach ($values as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix.'['.$key.']';
            if (is_array($value)) {
                $flat += $this->flatten($value, $name);
            } elseif (is_scalar($value) || $value === null) {
                $flat[$name] = (string) $value;
            }
        }

        return $flat;
    }

    /**
     * @param  array<array-key, mixed>  $files
     * @return array<string, UploadedFile>
     */
    private function flattenFiles(array $files, string $prefix = ''): array
    {
        $flat = [];
        foreach ($files as $key => $file) {
            $name = $prefix === '' ? (string) $key : $prefix.'['.$key.']';
            if (is_array($file)) {
                $flat += $this->flattenFiles($file, $name);
            } elseif ($file instanceof UploadedFile && $file->isValid()) {
                $flat[$name] = $file;
            }
        }

        return $flat;
    }

    /**
     * @return array<string, string>
     */
    private function responseHeaders(ClientResponse $response): array
    {
        $headers = [];
        foreach ($response->headers() as $name => $values) {
            $lower = strtolower((string) $name);
            if (in_array($lower, [...self::HOP_BY_HOP, ...self::NOT_RETURNED], true) || str_starts_with($lower, 'x-sl-')) {
                continue;
            }
            $headers[$lower] = implode(', ', (array) $values);
        }

        return self::confined($headers);
    }

    /**
     * A function answers on the origin of the API, where the session cookie
     * of the Studio lives: what it returns must never run as a page there.
     * As Supabase does, HTML becomes plain text, and every answer is
     * sandboxed and never sniffed.
     *
     * @param  array<string, string>  $headers
     * @return array<string, string>
     */
    public static function confined(array $headers): array
    {
        $type = strtolower(trim(explode(';', $headers['content-type'] ?? '')[0]));
        if (in_array($type, ['text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/xml', 'application/xml'], true)) {
            $headers['content-type'] = 'text/plain; charset=utf-8';
        }

        $headers['x-content-type-options'] = 'nosniff';
        $headers['content-security-policy'] = 'sandbox; default-src \'none\'';

        return $headers;
    }

    /**
     * The code of a project of the registry lives under _projects/<ref>/,
     * which the router takes from `x-sl-function-dir`. Without the relay
     * secret anybody who reaches the runtime could name another project's
     * directory: the functions of a project are refused (503) instead.
     */
    private function misconfigured(EdgeFunction $function): ?JsonResponse
    {
        if ((string) config('functions.relay_secret', '') !== '' || $this->store->directoryKey($function->slug) === $function->slug) {
            return null;
        }

        return InvokeEdgeFunctionController::refusal('functions_relay_secret_required', __('edge_functions.relay_secret_required'), 503);
    }

    private function unreachable(ConnectionException $exception): JsonResponse
    {
        report($exception);

        $timeout = str_contains(strtolower($exception->getMessage()), 'timed out') || str_contains($exception->getMessage(), 'cURL error 28');

        return $timeout
            ? InvokeEdgeFunctionController::refusal('functions_timeout', __('edge_functions.timeout'), 504)
            : InvokeEdgeFunctionController::refusal('functions_unreachable', __('edge_functions.unreachable'), 502);
    }
}
