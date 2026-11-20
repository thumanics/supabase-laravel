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
use Illuminate\Support\Facades\Cache;

/**
 * MTN MoMo Collection API (https://momodeveloper.mtn.com, product Collection).
 *
 * - Hosts: sandbox https://sandbox.momodeveloper.mtn.com, production
 *   https://proxy.momoapi.mtn.com.
 * - API user and key (sandbox provisioning: POST /v1_0/apiuser, POST
 *   /v1_0/apiuser/{id}/apikey; production: the MoMo portal), subscription key
 *   in `Ocp-Apim-Subscription-Key`.
 * - Token: POST /collection/token/ with Basic base64(api_user:api_key).
 * - POST /collection/v1_0/requesttopay (202), headers Authorization Bearer,
 *   `X-Reference-Id` (UUID v4: our payment id, which makes the call
 *   idempotent), `X-Target-Environment` (sandbox, or the country environment),
 *   `X-Callback-Url`; body {amount, currency, externalId, payer{partyIdType
 *   MSISDN, partyId}, payerMessage, payeeNote}. The sandbox only accepts EUR.
 * - GET /collection/v1_0/requesttopay/{referenceId}: status PENDING,
 *   SUCCESSFUL, FAILED and a reason.
 * - The callback is not signed: it is read as a hint and the status is always
 *   confirmed by the status query before anything changes.
 */
class MtnMomoGateway implements PaymentGateway
{
    use GatewayHelpers;

    public function name(): string
    {
        return 'mtn_momo';
    }

    public function configured(): bool
    {
        foreach (['subscription_key', 'api_user', 'api_key'] as $key) {
            if ($this->setting('mtn_momo', $key) === '') {
                return false;
            }
        }

        return true;
    }

    public function currencies(): array
    {
        return $this->isTest() ? ['XOF', 'XAF', 'GHS', 'EUR'] : ['XOF', 'XAF', 'GHS'];
    }

    public function requiresPhone(): bool
    {
        return true;
    }

    public function supportsRefund(): bool
    {
        return false;
    }

    public function create(Payment $payment, ?string $phone): ChargeResult
    {
        if ($phone === null) {
            throw new PaymentGatewayException('A phone number is required for MTN MoMo.', true);
        }

        $note = PaymentScrubber::text($payment->description ?? 'Payment', 60) ?? 'Payment';
        $body = [
            'amount' => PaymentMoney::toMajorString($payment->amount, $payment->currency),
            'currency' => $this->isTest() ? 'EUR' : $payment->currency,
            'externalId' => $payment->reference,
            'payer' => ['partyIdType' => 'MSISDN', 'partyId' => ltrim($phone, '+')],
            'payerMessage' => $note,
            'payeeNote' => $note,
        ];

        $response = $this->send(fn () => $this->authorized($payment->id)
            ->withHeaders(['X-Callback-Url' => $this->webhookUrl('mtn_momo')])
            ->post($this->base().'/collection/v1_0/requesttopay', $body), 'MTN MoMo request');

        if ($response->status() !== 202 && ! $response->successful()) {
            $this->fail($response, 'MTN MoMo refused the request');
        }

        return new ChargeResult($payment->id, null, 'PENDING');
    }

    public function status(Payment $payment): StatusResult
    {
        $response = $this->send(fn () => $this->authorized(null)
            ->get($this->base().'/collection/v1_0/requesttopay/'.rawurlencode($payment->id)), 'MTN MoMo status');

        if ($response->status() === 404) {
            return StatusResult::unknown();
        }

        if (! $response->successful()) {
            $this->fail($response, 'MTN MoMo status failed');
        }

        $reason = $response->json('reason');
        $reason = is_array($reason) ? ($reason['message'] ?? $reason['code'] ?? null) : $reason;
        $result = $this->map($response->json('status'));

        return new StatusResult($result->state, $result->providerStatus, is_string($reason) ? PaymentScrubber::text($reason) : null);
    }

    public function refund(Payment $payment): void
    {
        throw new PaymentGatewayException('MTN MoMo refunds are not available through this API.', true);
    }

    public function parseWebhook(Request $request): ?WebhookEnvelope
    {
        $reference = $request->input('externalId');

        if (! is_string($reference) || $reference === '') {
            return null;
        }

        $result = $this->map($request->input('status'));

        return new WebhookEnvelope(null, ['reference' => $reference], $result->state, $result->providerStatus);
    }

    public function authenticate(Request $request, ?Payment $payment): string
    {
        return PaymentEvent::UNSIGNED;
    }

    public function webhookIsTrusted(): bool
    {
        return false;
    }

    private function map(mixed $status): StatusResult
    {
        $word = is_string($status) ? strtoupper($status) : '';

        return new StatusResult(match ($word) {
            'SUCCESSFUL' => Payment::SUCCEEDED,
            'FAILED' => Payment::FAILED,
            'PENDING' => Payment::PENDING,
            default => null,
        }, PaymentScrubber::status($word));
    }

    private function isTest(): bool
    {
        return $this->setting('mtn_momo', 'mode') !== 'production';
    }

    private function base(): string
    {
        return $this->isTest() ? 'https://sandbox.momodeveloper.mtn.com' : 'https://proxy.momoapi.mtn.com';
    }

    private function environment(): string
    {
        return $this->isTest() ? 'sandbox' : $this->setting('mtn_momo', 'target_environment');
    }

    private function authorized(?string $referenceId): PendingRequest
    {
        $request = $this->http()->withToken($this->token())->withHeaders([
            'X-Target-Environment' => $this->environment(),
            'Ocp-Apim-Subscription-Key' => $this->setting('mtn_momo', 'subscription_key'),
        ]);

        return $referenceId !== null ? $request->withHeaders(['X-Reference-Id' => $referenceId]) : $request;
    }

    private function token(): string
    {
        $user = $this->setting('mtn_momo', 'api_user');
        $key = $this->setting('mtn_momo', 'api_key');
        $subscription = $this->setting('mtn_momo', 'subscription_key');

        return Cache::remember('payments.mtn.token.'.sha1($user.'|'.$key.'|'.$this->base()), 3000, function () use ($user, $key, $subscription): string {
            $response = $this->send(
                fn () => $this->http()->withHeaders([
                    'Authorization' => 'Basic '.base64_encode($user.':'.$key),
                    'Ocp-Apim-Subscription-Key' => $subscription,
                ])->post($this->base().'/collection/token/'),
                'MTN MoMo token',
            );

            $token = $response->json('access_token');

            if (! $response->successful() || ! is_string($token) || $token === '') {
                throw new PaymentGatewayException('MTN MoMo refused the credentials.', false);
            }

            return $token;
        });
    }
}
