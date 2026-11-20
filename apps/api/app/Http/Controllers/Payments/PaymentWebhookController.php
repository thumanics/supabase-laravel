<?php

declare(strict_types=1);

namespace App\Http\Controllers\Payments;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Services\Payments\PaymentGatewayException;
use App\Services\Payments\PaymentProviders;
use App\Services\Payments\PaymentScrubber;
use App\Services\Payments\PaymentService;
use App\Services\Payments\WebhookEnvelope;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * POST /api/payments/webhooks/{provider}: public, verified, idempotent.
 *
 * - Wave: HMAC-SHA256 `Wave-Signature` (timestamp window, constant-time compare);
 * - Orange Money: `notif_token` equal to the one received at creation;
 * - MTN MoMo: nothing is signed, the callback is only a hint and the status
 *   endpoint of MTN is asked before anything changes.
 *
 * A signature that does not verify is a 401 and is logged (without the body).
 * A verified event that names no payment is a 202. A final state is never
 * overwritten (PaymentService). Every call leaves a line in payment_events.
 */
class PaymentWebhookController extends Controller
{
    public function __invoke(Request $request, string $provider, PaymentProviders $providers, PaymentService $payments): JsonResponse
    {
        abort_unless(PaymentProviders::exists($provider) && $providers->isEnabled($provider), 404);

        $gateway = $providers->gateway($provider);
        $envelope = $gateway->parseWebhook($request);
        $payment = $envelope !== null ? $this->find($provider, $envelope) : null;
        $signature = $gateway->authenticate($request, $payment);

        if (! in_array($signature, [PaymentEvent::VALID, PaymentEvent::UNSIGNED], true)) {
            $this->record($provider, $payment, $signature, 'rejected');

            return new JsonResponse(['message' => 'Unauthorized.'], 401);
        }

        if ($envelope === null) {
            $this->record($provider, null, $signature, 'ignored_event');

            return new JsonResponse(['data' => ['ignored' => true]], 202);
        }

        if ($payment === null) {
            $this->record($provider, null, $signature, 'unknown_payment');

            return new JsonResponse(['data' => ['ignored' => true]], 202);
        }

        if (! $gateway->webhookIsTrusted()) {
            try {
                $seen = $gateway->status($payment);
            } catch (PaymentGatewayException $e) {
                $this->record($provider, $payment, $signature, 'confirmation_failed: '.PaymentScrubber::text($e->getMessage(), 150));

                return new JsonResponse(['data' => ['deferred' => true]], 202);
            }

            $payments->observe($payment->id, PaymentEvent::WEBHOOK, $seen, ['signature' => $signature, 'note' => 'confirmed_by_status']);

            return new JsonResponse(['data' => ['received' => true]]);
        }

        $payments->observe($payment->id, PaymentEvent::WEBHOOK, $envelope, ['signature' => $signature, 'external_id' => $envelope->eventId]);

        return new JsonResponse(['data' => ['received' => true]]);
    }

    private function find(string $provider, WebhookEnvelope $envelope): ?Payment
    {
        $query = Payment::query()->where('provider', $provider);

        foreach (['id', 'reference', 'provider_reference'] as $column) {
            if (isset($envelope->lookup[$column])) {
                $found = (clone $query)->where($column, $envelope->lookup[$column])->first();

                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    private function record(string $provider, ?Payment $payment, string $signature, string $note): void
    {
        PaymentEvent::create([
            'payment_id' => $payment?->id,
            'provider' => $provider,
            'type' => PaymentEvent::WEBHOOK,
            'signature' => $signature,
            'from_status' => $payment?->status,
            'to_status' => $payment?->status,
            'note' => $note,
        ]);
    }
}
