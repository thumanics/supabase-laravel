<?php

declare(strict_types=1);

namespace App\Services\Studio\Ai;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\PendingRequest;
use Throwable;

/**
 * Shared plumbing of the HTTP providers: the address is vetted and pinned
 * at the moment of the call, no redirect is followed, the call has a
 * timeout and the answer a size limit (the transfer is cut as soon as it is
 * known to be too large, and a compressed answer is refused). A failure is a short code, never the body of the
 * provider.
 */
abstract class HttpChatProvider implements ChatProvider
{
    public function __construct(
        protected readonly Http $http,
        protected readonly AiEndpointGuard $guard,
        protected readonly string $url,
        protected readonly string $model,
        protected readonly int $timeout = 60,
        protected readonly int $maxBytes = 262144,
    ) {}

    abstract protected function endpoint(): string;

    /**
     * @return array<string, mixed>
     */
    abstract protected function body(string $system, string $user, int $maxTokens): array;

    /**
     * The text of the answer, or null when the payload has not the expected shape.
     *
     * @param  array<string, mixed>  $payload
     */
    abstract protected function text(array $payload): ?string;

    protected function authorize(PendingRequest $request): PendingRequest
    {
        return $request;
    }

    public function complete(string $system, string $user, int $maxTokens): string
    {
        $endpoint = $this->endpoint();
        $options = $this->guard->vet($endpoint);
        $limit = max(1, $this->maxBytes);
        $tooLarge = false;

        try {
            $request = $this->http->timeout(max(1, $this->timeout))
                ->connectTimeout(min(10, max(1, $this->timeout)))
                ->withoutRedirecting()
                ->withOptions(['decode_content' => false] + $options + ['progress' => function (int $expected, int $received) use ($limit, &$tooLarge): bool {
                    return $tooLarge = $tooLarge || $expected > $limit || $received > $limit;
                }])
                ->acceptJson()
                ->asJson();

            $response = $this->authorize($request)->post($endpoint, $this->body($system, $user, $maxTokens));
        } catch (Throwable $exception) {
            if ($tooLarge) {
                throw new AiException('response_too_large', 502, [], $exception);
            }

            $timedOut = $exception instanceof ConnectionException
                && (str_contains(strtolower($exception->getMessage()), 'timed out') || str_contains($exception->getMessage(), 'cURL error 28'));

            throw new AiException($timedOut ? 'provider_timeout' : 'provider_unreachable', $timedOut ? 504 : 502, [], $exception);
        }

        if (! $response->successful()) {
            throw new AiException(in_array($response->status(), [401, 403], true) ? 'provider_refused' : 'provider_error', 502);
        }

        if ($this->isEncoded($response->header('Content-Encoding'))) {
            throw new AiException('provider_invalid_answer', 502);
        }

        $raw = $response->body();

        if ((int) $response->header('Content-Length') > $limit || strlen($raw) > $limit) {
            throw new AiException('response_too_large', 502);
        }

        $payload = json_decode($raw, true);
        $text = is_array($payload) ? $this->text($payload) : null;

        if ($text === null || trim($text) === '') {
            throw new AiException('provider_invalid_answer', 502);
        }

        return $text;
    }

    /**
     * No compression is asked for and none is undone (decode_content), so
     * that the size limit counts the bytes that were read: an answer that is
     * encoded all the same is refused.
     */
    private function isEncoded(string $encoding): bool
    {
        return ! in_array(strtolower(trim($encoding)), ['', 'identity'], true);
    }
}
