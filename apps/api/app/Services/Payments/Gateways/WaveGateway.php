<?php

declare(strict_types=1);

namespace App\Services\Payments\Gateways;

use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Services\Payments\ChargeResult;
use App\Services\Payments\PaymentGateway;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentMoney;
use App\Services\Payments\PaymentScrubber;
use App\Services\Payments\StatusResult;
use App\Services\Payments\WebhookEnvelope;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;

/**
 * Wave Checkout API (https://docs.wave.com/checkout, https://docs.wave.com/webhook).
 *
 * - POST /v1/checkout/sessions (amount as a string of major units, currency,
 *   client_reference, success_url, error_url, restrict_payer_mobile) returns
 *   `id` and `wave_launch_url`; GET /v1/checkout/sessions/{id} gives
 *   checkout_status (open, complete, expired) and payment_status (processing,
 *   cancelled, succeeded); POST /v1/checkout/sessions/{id}/refund refunds.
 * - Auth: `Authorization: Bearer <api key>`.
 * - Webhooks: `Wave-Signature: t=<unix>,v1=<hex>[,v1=<hex>]`, v1 = HMAC-SHA256
 *   of `<t><raw body>` with the signing secret; older than 5 minutes is
 *   refused. Events checkout.session.completed / .payment_failed, envelope
 *   {id, type, data}.
 *
 * Wave has one host: the mode only tells which kind of key is configured.
 */
class WaveGateway implements PaymentGateway
{
    use GatewayHelpers;

    private const BASE = 'https://api.wave.com';

    public const TOLERANCE = 300;

    public function name(): string
    {
        return 'wave';
    }

    public function configured(): bool
    {
        return $this->setting('wave', 'api_key') !== '' && $this->setting('wave', 'webhook_secret') !== '';
    }

    public function currencies(): array
    {
        return ['XOF'];
    }

    public function requiresPhone(): bool
    {
        return false;
    }

    public function supportsRefund(): bool
    {
        return true;
    }

    public function create(Payment $payment, ?string $phone): ChargeResult
    {
        $body = [
            'amount' => PaymentMoney::toMajorString($payment->amount, $payment->currency),
            'currency' => $payment->currency,
            'client_reference' => $payment->reference,
            'success_url' => $this->returnUrl($payment->id, 'success'),
            'error_url' => $this->returnUrl($payment->id, 'error'),
        ];

        if ($phone !== null) {
            $body['restrict_payer_mobile'] = '+'.ltrim($phone, '+');
        }

        $response = $this->send(fn () => $this->client()->post(self::BASE.'/v1/checkout/sessions', $body), 'Wave checkout');

        if (! $response->successful()) {
            $this->fail($response, 'Wave refused the checkout');
        }

        $id = $response->json('id');
        $url = $response->json('wave_launch_url');

        if (! is_string($id) || $id === '' || ! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw new PaymentGatewayException('Wave answered without a checkout.', true);
        }

        return new ChargeResult($id, $url, PaymentScrubber::status($response->json('payment_status')));
    }

    public function status(Payment $payment): StatusResult
    {
        if ($payment->provider_reference === null) {
            return StatusResult::unknown();
        }

        $response = $this->send(
            fn () => $this->client()->get(self::BASE.'/v1/checkout/sessions/'.rawurlencode($payment->provider_reference)),
            'Wave status',
        );

        if ($response->status() === 404) {
            return StatusResult::unknown();
        }

        if (! $response->successful()) {
            $this->fail($response, 'Wave status failed');
        }

        return $this->map((array) $response->json());
    }

    public function refund(Payment $payment): void
    {
        if ($payment->provider_reference === null) {
            throw new PaymentGatewayException('Nothing to refund at Wave.', true);
        }

        $response = $this->send(
            fn () => $this->client()->post(self::BASE.'/v1/checkout/sessions/'.rawurlencode($payment->provider_reference).'/refund'),
            'Wave refund',
        );

        if (! $response->successful()) {
            $this->fail($response, 'Wave refused the refund');
        }
    }

    public function parseWebhook(Request $request): ?WebhookEnvelope
    {
        $event = json_decode($request->getContent(), true);

        if (! is_array($event) || ! is_array($event['data'] ?? null) || ! is_string($event['type'] ?? null)) {
            return null;
        }

        if (! in_array($event['type'], ['checkout.session.completed', 'checkout.session.payment_failed'], true)) {
            return null;
        }

        /** @var array<string, mixed> $data */
        $data = $event['data'];
        $lookup = [];

        if (isset($data['id']) && is_string($data['id'])) {
            $lookup['provider_reference'] = $data['id'];
        }
        if (isset($data['client_reference']) && is_string($data['client_reference'])) {
            $lookup['reference'] = $data['client_reference'];
        }

        if ($event['type'] === 'checkout.session.payment_failed') {
            $error = is_array($data['last_payment_error'] ?? null) ? $data['last_payment_error'] : [];
            $result = new StatusResult(Payment::PENDING, 'payment_failed', PaymentScrubber::text(is_string($error['message'] ?? null) ? $error['message'] : 'payment attempt failed'));
        } else {
            $result = $this->map($data);
        }

        return new WebhookEnvelope(
            is_string($event['id'] ?? null) ? substr($event['id'], 0, 128) : null,
            $lookup,
            $result->state,
            $result->providerStatus,
            $result->reason,
            $result->amount,
            $result->currency,
            $result->amountUnreadable,
        );
    }

    public function authenticate(Request $request, ?Payment $payment): string
    {
        $header = (string) $request->header('Wave-Signature', '');

        if ($header === '') {
            return PaymentEvent::MISSING;
        }

        $timestamp = null;
        $signatures = [];

        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't') {
                $timestamp = $value;
            } elseif ($key === 'v1' && $value !== '') {
                $signatures[] = $value;
            }
        }

        $secret = $this->setting('wave', 'webhook_secret');

        if ($timestamp === null || ! ctype_digit($timestamp) || $signatures === [] || $secret === '') {
            return PaymentEvent::INVALID;
        }

        $expected = hash_hmac('sha256', $timestamp.$request->getContent(), $secret);
        $matched = false;

        foreach ($signatures as $signature) {
            $matched = hash_equals($expected, $signature) || $matched;
        }

        if (! $matched) {
            return PaymentEvent::INVALID;
        }

        return abs(time() - (int) $timestamp) > self::TOLERANCE ? PaymentEvent::STALE : PaymentEvent::VALID;
    }

    public function webhookIsTrusted(): bool
    {
        return true;
    }

    /**
     * @param  array<string, mixed>  $data  a checkout session
     */
    private function map(array $data): StatusResult
    {
        $payment = (string) ($data['payment_status'] ?? '');
        $checkout = (string) ($data['checkout_status'] ?? '');
        $state = match (true) {
            $payment === 'succeeded' => Payment::SUCCEEDED,
            $payment === 'cancelled' => Payment::CANCELLED,
            $checkout === 'expired' => Payment::EXPIRED,
            default => Payment::PENDING,
        };
        $currency = is_string($data['currency'] ?? null) ? $data['currency'] : null;

        $amount = $currency !== null ? PaymentMoney::toMinor($data['amount'] ?? null, $currency) : null;
        // An amount that is there but cannot be read is not "no amount".
        $unreadable = $amount === null && ($data['amount'] ?? null) !== null;

        return new StatusResult(
            $state,
            PaymentScrubber::status($payment !== '' ? $payment : $checkout),
            null,
            $amount,
            $currency,
            $unreadable,
        );
    }

    private function client(): PendingRequest
    {
        return $this->http()->withToken($this->setting('wave', 'api_key'));
    }
}
