<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\Payment;
use Illuminate\Http\Request;

/**
 * One mobile money provider. Endpoints are fixed per mode inside each
 * implementation; credentials come from the platform settings.
 */
interface PaymentGateway
{
    public const VALID = 'valid';

    public function name(): string;

    public function configured(): bool;

    /**
     * @return list<string> currencies accepted in the current mode
     */
    public function currencies(): array;

    public function requiresPhone(): bool;

    public function supportsRefund(): bool;

    /**
     * Creates the payment at the provider.
     *
     * @throws PaymentGatewayException
     */
    public function create(Payment $payment, ?string $phone): ChargeResult;

    /**
     * Asks the provider where the payment stands.
     *
     * @throws PaymentGatewayException
     */
    public function status(Payment $payment): StatusResult;

    /**
     * @throws PaymentGatewayException
     */
    public function refund(Payment $payment): void;

    /**
     * Reads the request without trusting it. Null: not a payment event.
     */
    public function parseWebhook(Request $request): ?WebhookEnvelope;

    /**
     * The authenticity of the webhook: a PaymentEvent signature word
     * (valid, invalid, stale, missing) or `none` when the protocol signs
     * nothing (the callback is then only a hint, confirmed by status()).
     */
    public function authenticate(Request $request, ?Payment $payment): string;

    /**
     * True when an authenticated webhook may be applied as it claims; false
     * when it is a hint to confirm with status() first.
     */
    public function webhookIsTrusted(): bool;
}
