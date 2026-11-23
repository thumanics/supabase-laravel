<?php

declare(strict_types=1);

namespace App\Services\AuthHooks;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;
use SupabaseLaravel\Auth\Contracts\OutboundUrlGuard;
use SupabaseLaravel\Auth\Support\UrlGuard;
use Throwable;

/**
 * Posts the event to a webhook, signed like Standard Webhooks
 * (https://www.standardwebhooks.com): headers `webhook-id`,
 * `webhook-timestamp` and `webhook-signature: v1,<base64 HMAC-SHA256>` over
 * `{id}.{timestamp}.{body}`, the body being the exact bytes sent.
 *
 * The address goes through the outbound guard of the application
 * (OutboundUrlGuard: link-local and metadata addresses refused, the checked
 * address pinned for the call) and, unless auth-hooks.http.allow_private_networks,
 * the pinned address must be a public one. https only, a short timeout, no
 * redirect followed, an answer of bounded size.
 */
class HttpHookRunner
{
    public const SECRET_PREFIX = 'whsec_';

    public function __construct(
        private readonly OutboundUrlGuard $guard,
        private readonly UrlGuard $addresses,
    ) {}

    public static function generateSecret(): string
    {
        return self::SECRET_PREFIX.base64_encode(random_bytes(32));
    }

    /**
     * The signature header value for a body, as the receiver recomputes it.
     */
    public static function sign(string $secret, string $id, int $timestamp, string $body): string
    {
        $raw = str_starts_with($secret, self::SECRET_PREFIX) ? base64_decode(substr($secret, strlen(self::SECRET_PREFIX)), true) : $secret;
        $key = is_string($raw) && $raw !== '' ? $raw : $secret;

        return 'v1,'.base64_encode(hash_hmac('sha256', "{$id}.{$timestamp}.{$body}", $key, true));
    }

    /**
     * The HTTP client options for a URL that may be called.
     *
     * @return array<string, mixed>
     *
     * @throws HookError
     */
    public function vet(string $url): array
    {
        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
        $host = is_array($parts) ? trim(strtolower((string) ($parts['host'] ?? '')), '[]') : '';

        if ($host === '' || ! in_array($scheme, ['https', 'http'], true)) {
            throw new HookError('unsafe_url', 'The URL must be absolute.');
        }

        if ($scheme !== 'https' && (bool) config('auth-hooks.http.require_https', true)) {
            throw new HookError('unsafe_url', 'The URL must use https.');
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new HookError('unsafe_url', 'The URL must not carry credentials or a fragment.');
        }

        try {
            $options = $this->guard->options($url);
        } catch (RuntimeException $exception) {
            throw new HookError('unsafe_url', $exception->getMessage(), $exception);
        }

        if (! (bool) config('auth-hooks.http.allow_private_networks', false)) {
            foreach ($this->reached($host, $options) as $address) {
                if ($this->addresses->isPrivateAddress($address)) {
                    throw new HookError('unsafe_url', 'The address is private or reserved.');
                }
            }
        }

        return $options;
    }

    /**
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     *
     * @throws HookError
     */
    public function call(string $url, string $secret, array $event, int $timeoutMs): array
    {
        if ($secret === '') {
            throw new HookError('misconfigured', 'The webhook has no signing secret.');
        }

        $options = $this->vet($url);
        $body = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);

        if ($body === false) {
            throw new HookError('invalid_event', 'The event could not be encoded.');
        }

        $id = 'msg_'.Str::ulid();
        $timestamp = time();
        $seconds = max(0.1, $timeoutMs / 1000);
        $limit = max(1, (int) config('auth-hooks.max_response_bytes', 65536));
        $tooLarge = false;

        try {
            $response = Http::timeout($seconds)
                ->connectTimeout($seconds)
                ->withoutRedirecting()
                // The transfer is stopped as soon as the answer is known to be
                // (Content-Length) or has become larger than the limit: it is
                // never downloaded whole first. No compression is asked for or
                // undone, so that the limit counts the bytes that were read.
                ->withOptions(['decode_content' => false] + $options + ['progress' => function (int $expected, int $received) use ($limit, &$tooLarge): bool {
                    return $tooLarge = $tooLarge || $expected > $limit || $received > $limit;
                }])
                ->withHeaders([
                    'webhook-id' => $id,
                    'webhook-timestamp' => (string) $timestamp,
                    'webhook-signature' => self::sign($secret, $id, $timestamp, $body),
                    'Accept' => 'application/json',
                ])
                ->withBody($body, 'application/json')
                ->post($url);
        } catch (Throwable $exception) {
            if ($tooLarge) {
                throw new HookError('invalid_response', 'The answer of the webhook is too large.', $exception);
            }

            if (! $exception instanceof ConnectionException) {
                throw new HookError('unreachable', class_basename($exception), $exception);
            }

            $timedOut = str_contains(strtolower($exception->getMessage()), 'timed out') || str_contains($exception->getMessage(), 'cURL error 28');

            throw new HookError($timedOut ? 'timeout' : 'unreachable', $timedOut ? 'The webhook did not answer in time.' : 'The webhook could not be reached.', $exception);
        }

        if (! $response->successful()) {
            throw new HookError('http_status', 'The webhook answered HTTP '.$response->status().'.');
        }

        if (! in_array(strtolower(trim($response->header('Content-Encoding'))), ['', 'identity'], true)) {
            throw new HookError('invalid_response', 'The answer of the webhook is compressed.');
        }

        if ((int) $response->header('Content-Length') > $limit) {
            throw new HookError('invalid_response', 'The answer of the webhook is too large.');
        }

        $raw = $response->body();

        if (strlen($raw) > $limit) {
            throw new HookError('invalid_response', 'The answer of the webhook is too large.');
        }

        // 204, or an empty body: nothing to say, which is an agreement.
        if (trim($raw) === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            throw new HookError('invalid_response', 'The webhook did not answer a JSON object.');
        }

        return $decoded;
    }

    /**
     * The addresses the call will connect to: the ones the guard pinned, or
     * the host itself when it is a literal address.
     *
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private function reached(string $host, array $options): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }

        $pins = defined('CURLOPT_RESOLVE') ? (array) ($options['curl'][CURLOPT_RESOLVE] ?? []) : [];
        $addresses = [];

        foreach ($pins as $pin) {
            // host:port:address[,address]; an IPv6 address is in brackets.
            $list = is_string($pin) ? (explode(':', $pin, 3)[2] ?? '') : '';

            foreach (explode(',', $list) as $address) {
                $address = trim($address, '[] ');

                if ($address !== '') {
                    $addresses[] = $address;
                }
            }
        }

        // Nothing pinned: the name cannot be vouched for.
        if ($addresses === []) {
            throw new HookError('unsafe_url', 'The address of the host could not be checked.');
        }

        return $addresses;
    }
}
