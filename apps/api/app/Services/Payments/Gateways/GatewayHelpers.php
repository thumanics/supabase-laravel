<?php

declare(strict_types=1);

namespace App\Services\Payments\Gateways;

use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentScrubber;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Shared by the three gateways: one HTTP client (short timeouts, no redirect,
 * HTTPS endpoints fixed by the gateway) and the scrubbing of provider errors.
 */
trait GatewayHelpers
{
    protected function http(): PendingRequest
    {
        return Http::timeout(15)->connectTimeout(5)->withoutRedirecting()->acceptJson();
    }

    /**
     * Runs a call; a network failure is an unknown outcome.
     *
     * @param  callable(): Response  $call
     *
     * @throws PaymentGatewayException
     */
    protected function send(callable $call, string $what): Response
    {
        try {
            return $call();
        } catch (ConnectionException) {
            throw new PaymentGatewayException($what.': the provider could not be reached.');
        }
    }

    /**
     * The error of a response, scrubbed. A 4xx (but not 408 / 429) is the
     * provider's refusal: nothing was created.
     *
     * @throws PaymentGatewayException
     */
    protected function fail(Response $response, string $what): never
    {
        $body = $response->json();
        $message = null;

        if (is_array($body)) {
            foreach (['message', 'error_description', 'detail', 'error', 'code'] as $key) {
                if (isset($body[$key]) && is_string($body[$key])) {
                    $message = $body[$key];
                    break;
                }
            }
        }

        $status = $response->status();
        $definitive = $status >= 400 && $status < 500 && ! in_array($status, [408, 429], true);

        throw new PaymentGatewayException(
            $what.' ('.$status.')'.($message !== null ? ': '.PaymentScrubber::text($message, 120) : ''),
            $definitive,
        );
    }

    protected function returnUrl(string $paymentId, string $result): string
    {
        $base = (string) (config('payments.return_url') ?: config('app.url'));

        return rtrim($base, '/').(str_contains($base, '?') ? '&' : '?').http_build_query(['payment' => $paymentId, 'result' => $result]);
    }

    protected function webhookUrl(string $provider, string $query = ''): string
    {
        return rtrim((string) config('app.url'), '/').route('payments.webhooks', ['provider' => $provider], false).$query;
    }

    protected function setting(string $provider, string $key): string
    {
        return (string) config("payments.{$provider}.{$key}", '');
    }
}
