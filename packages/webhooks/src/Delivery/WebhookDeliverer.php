<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Delivery;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Client\Factory as Http;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Psr\Log\LoggerInterface;
use SupabaseLaravel\Webhooks\Jobs\DeliverWebhook;
use SupabaseLaravel\Webhooks\Models\Webhook;
use SupabaseLaravel\Webhooks\Models\WebhookDelivery;
use SupabaseLaravel\Webhooks\Support\Signature;
use SupabaseLaravel\Webhooks\Support\UrlPolicy;
use Throwable;

/**
 * Performs one attempt: signs the body, POSTs it, records the outcome on
 * the delivery row, and schedules the next attempt (a new pending row + a
 * delayed job) after backoff when it failed and attempts remain. A manual
 * replay is never retried automatically.
 *
 * A 2xx answer is the only success; a 3xx is not followed (redirects are
 * disabled so a target cannot bounce the request to an internal address),
 * and the connection is pinned to the addresses the policy just checked
 * (UrlPolicy::pinned), so the name cannot be resolved a second time to an
 * internal one.
 * The answer is streamed and only `response_body_limit` bytes of it are
 * read, so a target cannot make the worker buffer an arbitrarily large
 * body.
 */
class WebhookDeliverer
{
    public function __construct(
        protected Http $http,
        protected UrlPolicy $urls,
        protected ConnectionResolverInterface $db,
        protected Repository $config,
        protected LoggerInterface $log,
    ) {}

    public function deliver(int $deliveryId): ?WebhookDelivery
    {
        /** @var WebhookDelivery|null $delivery */
        $delivery = WebhookDelivery::query()->with('webhook')->find($deliveryId);

        if ($delivery === null || ! $delivery->isPending()) {
            return $delivery;
        }

        /** @var Webhook|null $webhook */
        $webhook = $delivery->webhook;

        if ($webhook === null || ! $webhook->enabled) {
            return $this->fail($delivery, 'The webhook is disabled.', retry: false);
        }

        if ($reason = $this->urls->reject($webhook->url)) {
            return $this->fail($delivery, "URL refused: {$reason}", retry: false);
        }

        $body = WebhookPayload::encode($delivery->payload);
        $timestamp = time();
        $timeout = $webhook->timeout_seconds ?? $this->timeout();
        $start = hrtime(true);

        try {
            $response = $this->http
                ->withHeaders(array_merge($webhook->customHeaders(), [
                    'Content-Type' => 'application/json',
                    'User-Agent' => (string) $this->config->get('webhooks.delivery.user_agent', 'supabase-laravel-webhooks/1.0'),
                    'X-Webhook-Id' => $delivery->event_id,
                    'X-Webhook-Attempt' => (string) $delivery->attempt,
                    'X-Webhook-Event' => $delivery->event_type,
                    'X-Webhook-Table' => $delivery->table_name,
                    $this->signatureHeader() => Signature::sign($webhook->secret, $body, $timestamp),
                ]))
                ->timeout($timeout)
                ->connectTimeout(min(5, $timeout))
                ->withoutRedirecting()
                ->withOptions(['stream' => true] + $this->urls->pinned($webhook->url))
                ->withBody($body, 'application/json')
                ->post($webhook->url);
        } catch (Throwable $exception) {
            $delivery->duration_ms = $this->elapsed($start);

            return $this->fail($delivery, mb_substr(get_class($exception).': '.$exception->getMessage(), 0, 2000), retry: true);
        }

        $delivery->duration_ms = $this->elapsed($start);
        $delivery->response_status = $response->status();
        $delivery->response_body = $this->readBody($response);

        if ($response->successful()) {
            $delivery->forceFill(['status' => WebhookDelivery::SUCCEEDED, 'error' => null, 'completed_at' => Carbon::now()])->save();

            return $delivery;
        }

        return $this->fail($delivery, "HTTP {$response->status()}", retry: true, response: $response);
    }

    protected function fail(WebhookDelivery $delivery, string $error, bool $retry, ?Response $response = null): WebhookDelivery
    {
        $connection = $this->db->connection();

        $connection->transaction(function () use ($delivery, $error, $retry): void {
            $delivery->forceFill(['status' => WebhookDelivery::FAILED, 'error' => $error, 'completed_at' => Carbon::now()])->save();

            if (! $retry || $delivery->manual || $delivery->attempt >= $this->maxAttempts()) {
                $this->log->warning("webhooks: delivery {$delivery->id} of webhook {$delivery->webhook_id} failed for good: {$error}");

                return;
            }

            $delay = $this->backoff($delivery->attempt);
            $next = $delivery->replicate(['status', 'response_status', 'response_body', 'error', 'duration_ms', 'completed_at', 'created_at']);
            $next->forceFill([
                'attempt' => $delivery->attempt + 1,
                'status' => WebhookDelivery::PENDING,
                'scheduled_at' => Carbon::now()->addSeconds($delay),
                'created_at' => Carbon::now(),
            ])->save();

            DeliverWebhook::dispatch($next->id)->delay($delay)->afterCommit();
        });

        return $delivery;
    }

    /**
     * Seconds to wait after the given attempt failed (config backoff list,
     * last value repeated).
     */
    public function backoff(int $failedAttempt): int
    {
        /** @var list<int|string> $steps */
        $steps = array_values((array) $this->config->get('webhooks.delivery.backoff', [10, 60, 300, 1800, 7200]));

        if ($steps === []) {
            return 60;
        }

        return max(0, (int) ($steps[min($failedAttempt, count($steps)) - 1]));
    }

    public function maxAttempts(): int
    {
        return max(1, (int) $this->config->get('webhooks.delivery.max_attempts', 5));
    }

    public function signatureHeader(): string
    {
        return (string) $this->config->get('webhooks.signature.header', 'X-Webhook-Signature');
    }

    protected function timeout(): int
    {
        return max(1, (int) $this->config->get('webhooks.delivery.timeout', 10));
    }

    /**
     * The first `response_body_limit` bytes of the streamed answer (valid
     * UTF-8, a cut multibyte sequence is scrubbed), then the stream is
     * closed: the rest is never downloaded.
     */
    protected function readBody(Response $response): string
    {
        $limit = max(0, (int) $this->config->get('webhooks.delivery.response_body_limit', 2000));
        $stream = $response->toPsrResponse()->getBody();
        $body = '';

        try {
            while ($limit > strlen($body) && ! $stream->eof()) {
                $chunk = $stream->read($limit - strlen($body));

                if ($chunk === '') {
                    break;
                }

                $body .= $chunk;
            }
        } catch (Throwable) {
            // A body that cannot be read is not a failure of the delivery.
        } finally {
            $stream->close();
        }

        return mb_scrub(substr($body, 0, $limit));
    }

    protected function elapsed(int|float $start): int
    {
        return (int) round((hrtime(true) - $start) / 1_000_000);
    }
}
