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
use Illuminate\Support\Str;

/**
 * Orange Money Web Payment (Orange Developer, API "Orange Money Web Payment /
 * M Payment in Africa", https://developer.orange.com/apis/om-webpay).
 *
 * - Token: POST https://api.orange.com/oauth/v3/token, `Authorization: Basic
 *   base64(client_id:client_secret)`, form grant_type=client_credentials.
 * - POST https://api.orange.com/orange-money-webpay/{dev|<country>}/v1/webpayment
 *   {merchant_key, currency, order_id, amount, return_url, cancel_url,
 *   notif_url, lang} returns `payment_url`, `pay_token`, `notif_token`.
 *   The sandbox is the `dev` path with the currency OUV; production uses the
 *   country path and the real currency.
 * - POST .../v1/transactionstatus {order_id, amount, pay_token}: status
 *   INITIATED, PENDING, SUCCESS, FAILED, EXPIRED.
 * - The notification posted to notif_url carries `status` and `notif_token`;
 *   it is accepted only when notif_token equals the one received at creation.
 *   notif_url carries our payment id (`?payment=`) so it can be found.
 *
 * The official portal is rendered by script: endpoint paths were confirmed
 * against public SDKs of the API, not against the live sandbox.
 */
class OrangeMoneyGateway implements PaymentGateway
{
    use GatewayHelpers;

    private const BASE = 'https://api.orange.com';

    public function name(): string
    {
        return 'orange_money';
    }

    public function configured(): bool
    {
        return $this->setting('orange_money', 'client_id') !== ''
            && $this->setting('orange_money', 'client_secret') !== ''
            && $this->setting('orange_money', 'merchant_key') !== '';
    }

    public function currencies(): array
    {
        return ['XOF', 'XAF', 'GNF'];
    }

    public function requiresPhone(): bool
    {
        return false;
    }

    public function supportsRefund(): bool
    {
        return false;
    }

    public function create(Payment $payment, ?string $phone): ChargeResult
    {
        $body = [
            'merchant_key' => $this->setting('orange_money', 'merchant_key'),
            'currency' => $this->providerCurrency($payment->currency),
            'order_id' => $payment->reference,
            'amount' => (int) PaymentMoney::toMajorString($payment->amount, $payment->currency),
            'return_url' => $this->returnUrl($payment->id, 'success'),
            'cancel_url' => $this->returnUrl($payment->id, 'cancelled'),
            'notif_url' => $this->webhookUrl('orange_money', '?'.http_build_query(['payment' => $payment->id])),
            'lang' => 'fr',
        ];

        $response = $this->send(fn () => $this->authorized()->post($this->path('webpayment'), $body), 'Orange Money payment');

        if (! $response->successful()) {
            $this->fail($response, 'Orange Money refused the payment');
        }

        $url = $response->json('payment_url');
        $payToken = $response->json('pay_token');
        $notifToken = $response->json('notif_token');

        if (! is_string($url) || ! str_starts_with($url, 'https://') || ! is_string($payToken) || ! is_string($notifToken)) {
            throw new PaymentGatewayException('Orange Money answered without a payment.', true);
        }

        return new ChargeResult($payment->reference, $url, 'INITIATED', ['pay_token' => $payToken, 'notif_token' => $notifToken]);
    }

    public function status(Payment $payment): StatusResult
    {
        $payToken = $payment->provider_data['pay_token'] ?? null;

        if (! is_string($payToken)) {
            return StatusResult::unknown();
        }

        $response = $this->send(fn () => $this->authorized()->post($this->path('transactionstatus'), [
            'order_id' => $payment->reference,
            'amount' => (int) PaymentMoney::toMajorString($payment->amount, $payment->currency),
            'pay_token' => $payToken,
        ]), 'Orange Money status');

        if ($response->status() === 404) {
            return StatusResult::unknown();
        }

        if (! $response->successful()) {
            $this->fail($response, 'Orange Money status failed');
        }

        return $this->map($response->json('status'));
    }

    public function refund(Payment $payment): void
    {
        throw new PaymentGatewayException('Orange Money refunds are not available through this API.', true);
    }

    public function parseWebhook(Request $request): ?WebhookEnvelope
    {
        $id = $request->query('payment');
        $status = $request->input('status');

        if (! is_string($id) || ! Str::isUuid($id) || ! is_string($status)) {
            return null;
        }

        $result = $this->map($status);

        return new WebhookEnvelope(null, ['id' => $id], $result->state, $result->providerStatus);
    }

    public function authenticate(Request $request, ?Payment $payment): string
    {
        $received = $request->input('notif_token');
        $expected = $payment?->provider_data['notif_token'] ?? null;

        if (! is_string($received) || $received === '') {
            return PaymentEvent::MISSING;
        }

        return is_string($expected) && $expected !== '' && hash_equals($expected, $received) ? PaymentEvent::VALID : PaymentEvent::INVALID;
    }

    public function webhookIsTrusted(): bool
    {
        return true;
    }

    private function map(mixed $status): StatusResult
    {
        $word = is_string($status) ? strtoupper($status) : '';

        return new StatusResult(match ($word) {
            'SUCCESS', 'SUCCESSFUL' => Payment::SUCCEEDED,
            'FAILED' => Payment::FAILED,
            'EXPIRED' => Payment::EXPIRED,
            'CANCELLED', 'CANCELED' => Payment::CANCELLED,
            'INITIATED', 'PENDING' => Payment::PENDING,
            default => null,
        }, PaymentScrubber::status($word));
    }

    private function isTest(): bool
    {
        return $this->setting('orange_money', 'mode') !== 'production';
    }

    private function providerCurrency(string $currency): string
    {
        return $this->isTest() ? 'OUV' : $currency;
    }

    private function path(string $action): string
    {
        $country = $this->isTest() ? 'dev' : strtolower($this->setting('orange_money', 'country'));

        if (! preg_match('/^[a-z]{2,3}$|^dev$/', $country)) {
            throw new PaymentGatewayException('The Orange Money country is not valid.', true);
        }

        return self::BASE.'/orange-money-webpay/'.$country.'/v1/'.$action;
    }

    private function authorized(): PendingRequest
    {
        return $this->http()->withToken($this->token());
    }

    private function token(): string
    {
        $id = $this->setting('orange_money', 'client_id');
        $secret = $this->setting('orange_money', 'client_secret');

        return Cache::remember('payments.orange.token.'.sha1($id.'|'.$secret.'|'.$this->setting('orange_money', 'mode')), 3300, function () use ($id, $secret): string {
            $response = $this->send(
                fn () => $this->http()->withHeaders(['Authorization' => 'Basic '.base64_encode($id.':'.$secret)])
                    ->asForm()->post(self::BASE.'/oauth/v3/token', ['grant_type' => 'client_credentials']),
                'Orange Money token',
            );

            $token = $response->json('access_token');

            if (! $response->successful() || ! is_string($token) || $token === '') {
                throw new PaymentGatewayException('Orange Money refused the credentials.', false);
            }

            return $token;
        });
    }
}
