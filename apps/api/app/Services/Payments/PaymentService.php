<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Events\PaymentStatusChanged;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The only place where a payment is created and where its status moves.
 *
 * State machine (every move under a row lock, in a transaction):
 *
 *   pending   -> succeeded | failed | cancelled | expired
 *   expired   -> succeeded   (our own timeout lost against the provider: only
 *                             on a verified webhook or a provider status)
 *   succeeded -> refunding   (a refund starts: row locked, BEFORE the provider is
 *                             called, so a second click or a retry is refused)
 *   refunding -> refunded    (refund accepted by the provider)
 *   refunding -> succeeded   (refund refused by the provider; reason in an event)
 *   A refunding payment only leaves through the refund path (a late webhook
 *   never moves it); an unknown outcome (timeout, 5xx) leaves it refunding
 *   until the reconciliation or a refresh asks the provider again.
 *   anything else is final: a late event never overwrites it.
 *
 * Nothing but a verified webhook or a provider status query reaches
 * `succeeded`: a client redirect is never read.
 */
class PaymentService
{
    public const METADATA_MAX_DEPTH = 3;

    /** @var array<string, list<string>> */
    private const TRANSITIONS = [
        Payment::PENDING => [Payment::SUCCEEDED, Payment::FAILED, Payment::CANCELLED, Payment::EXPIRED],
        Payment::EXPIRED => [Payment::SUCCEEDED],
        Payment::SUCCEEDED => [Payment::REFUNDING],
        Payment::REFUNDING => [Payment::REFUNDED, Payment::SUCCEEDED],
    ];

    public function __construct(private readonly PaymentProviders $providers) {}

    public static function canMove(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /**
     * Creates a payment, or returns the one this idempotency key already made.
     *
     * @param  array{provider: string, amount: int, currency: string, phone?: ?string, description?: ?string, metadata?: ?array<string, mixed>}  $input
     * @return array{payment: Payment, replayed: bool}
     *
     * @throws ValidationException
     * @throws PaymentConflict
     */
    public function create(User $user, array $input, string $idempotencyKey): array
    {
        $phone = isset($input['phone']) ? preg_replace('/\D+/', '', $input['phone']) : null;
        $phone = $phone === '' ? null : $phone;
        $metadata = $input['metadata'] ?? null;
        $hash = $this->fingerprint($input, $phone, $metadata);

        $existing = $this->existing($user, $idempotencyKey);

        if ($existing !== null) {
            return $this->replay($existing, $hash);
        }

        $this->guard($input, $phone);

        try {
            $payment = DB::transaction(function () use ($user, $input, $idempotencyKey, $hash, $phone, $metadata): Payment {
                $payment = Payment::create([
                    'user_id' => $user->getKey(),
                    'provider' => $input['provider'],
                    'status' => Payment::PENDING,
                    'amount' => $input['amount'],
                    'currency' => $input['currency'],
                    'description' => isset($input['description']) ? PaymentScrubber::clip(Str::limit((string) $input['description'], 140, ''), 140) : null,
                    'metadata' => $metadata === [] ? null : $metadata,
                    'idempotency_key' => $idempotencyKey,
                    'request_hash' => $hash,
                    'reference' => 'P'.strtoupper(Str::random(15)),
                    'phone_masked' => $phone !== null ? PaymentScrubber::maskPhone('+'.$phone) : null,
                ]);

                $this->log($payment, PaymentEvent::CREATED, to: Payment::PENDING);

                return $payment;
            });
        } catch (UniqueConstraintViolationException) {
            $existing = $this->existing($user, $idempotencyKey);

            if ($existing === null) {
                throw new PaymentConflict('The payment could not be created.');
            }

            return $this->replay($existing, $hash);
        }

        $this->submit($payment, $phone);

        return ['payment' => $payment->refresh(), 'replayed' => false];
    }

    /**
     * Applies what a provider reported (webhook or status query) to a payment.
     * A webhook event already recorded (same provider event id) is ignored.
     *
     * @param  array{signature?: ?string, external_id?: ?string, note?: ?string}  $context
     */
    public function observe(string $paymentId, string $source, StatusResult|WebhookEnvelope $seen, array $context = []): Payment
    {
        $to = $seen instanceof StatusResult ? $seen->state : $seen->claimedState;
        $providerStatus = $seen->providerStatus;
        $reason = $seen->reason;

        return DB::transaction(function () use ($paymentId, $source, $to, $providerStatus, $reason, $seen, $context): Payment {
            $payment = Payment::query()->whereKey($paymentId)->lockForUpdate()->firstOrFail();
            $from = $payment->status;
            $externalId = $context['external_id'] ?? null;

            if ($externalId !== null && PaymentEvent::query()->where('provider', $payment->provider)->where('external_id', $externalId)->exists()) {
                return $payment;
            }

            $note = $context['note'] ?? null;
            $moves = false;

            if ($to === null) {
                $note ??= 'unknown_status';
            } elseif ($to === Payment::SUCCEEDED && $this->mismatch($payment, $seen)) {
                $note = 'amount_mismatch';
            } elseif ($to === $from) {
                $note ??= $source === PaymentEvent::POLL ? null : 'no_change';
            } elseif (! self::canMove($from, $to) || ($from === Payment::REFUNDING && $source !== PaymentEvent::REFUND)) {
                $note = 'ignored_'.$from.'_to_'.$to;
            } else {
                $moves = true;
            }

            $payment->last_checked_at = now();

            if ($providerStatus !== null) {
                $payment->provider_status = $providerStatus;
            }

            if ($moves) {
                $payment->status = $to;

                if ($from === Payment::REFUNDING || $to === Payment::REFUNDING || $to === Payment::REFUNDED) {
                    // A refund moves the status only: the payment stays paid, no failure.
                } elseif ($to === Payment::SUCCEEDED) {
                    $payment->paid_at = now();
                    $payment->failure_reason = null;
                } else {
                    $payment->failure_reason = PaymentScrubber::clip($reason ?? ($to === Payment::EXPIRED ? 'expired' : $to), 200);
                }
            }

            $payment->save();

            if ($moves || $note !== null || $source === PaymentEvent::WEBHOOK) {
                $this->log($payment, $source, $context['signature'] ?? null, $externalId, $from, $moves ? $to : $from, $providerStatus, $note);
            }

            if ($moves) {
                event(PaymentStatusChanged::for($payment, $from));
            }

            return $payment;
        });
    }

    /**
     * Asks the provider and applies the answer. A provider that cannot be
     * reached leaves the payment as it is.
     */
    public function refresh(Payment $payment, string $source = PaymentEvent::POLL): Payment
    {
        if ($payment->status === Payment::REFUNDING) {
            return $this->settleRefund($payment);
        }

        if ($payment->status !== Payment::PENDING && $payment->status !== Payment::EXPIRED) {
            return $payment;
        }

        try {
            $result = $this->providers->gateway($payment->provider)->status($payment);
        } catch (PaymentGatewayException $e) {
            $payment->forceFill(['last_checked_at' => now()])->save();
            $this->log($payment, $source, note: 'status_failed: '.PaymentScrubber::text($e->getMessage(), 150));

            return $payment;
        }

        return $this->observe($payment->id, $source, $result);
    }

    /**
     * Expires a pending payment the provider no longer holds open.
     */
    public function expire(Payment $payment): Payment
    {
        return $this->observe($payment->id, PaymentEvent::SYSTEM, new StatusResult(Payment::EXPIRED, null, 'expired'), ['note' => 'ttl']);
    }

    /**
     * Refunds a succeeded payment. The row is locked and moved to `refunding`
     * BEFORE the provider is called: a second click or a retry finds it there
     * and is refused. Wave documents no idempotency key for its refund, but a
     * repeated refund of the same session just answers 200 again.
     *
     * @throws PaymentGatewayException a refusal (definitive: back to succeeded) or an unknown outcome (stays refunding)
     * @throws PaymentConflict a refund is already under way
     */
    public function refund(Payment $payment): Payment
    {
        $gateway = $this->providers->gateway($payment->provider);

        if (! $gateway->supportsRefund()) {
            throw new PaymentGatewayException('This payment cannot be refunded.', true);
        }

        DB::transaction(function () use ($payment): void {
            $locked = Payment::query()->whereKey($payment->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === Payment::REFUNDING) {
                throw new PaymentConflict('A refund of this payment is already under way.');
            }

            if ($locked->status !== Payment::SUCCEEDED) {
                throw new PaymentGatewayException('This payment cannot be refunded.', true);
            }

            $this->observe($locked->id, PaymentEvent::REFUND, new StatusResult(Payment::REFUNDING, 'refunding'), ['note' => 'refund_started']);
        });

        return $this->settleRefund($payment->refresh(), true);
    }

    /**
     * Asks the provider to refund a `refunding` payment and records the
     * answer: accepted -> refunded, refused -> back to succeeded (reason in
     * the event), unknown outcome -> stays refunding (and the error goes up
     * when `$raise`, the refund the administrator just asked for).
     */
    private function settleRefund(Payment $payment, bool $raise = false): Payment
    {
        try {
            $this->providers->gateway($payment->provider)->refund($payment);
        } catch (PaymentGatewayException $e) {
            $message = (string) PaymentScrubber::text($e->getMessage(), 150);

            if ($e->definitive) {
                $payment = $this->observe($payment->id, PaymentEvent::REFUND, new StatusResult(Payment::SUCCEEDED, 'refund_refused'), ['note' => 'refund_refused: '.$message]);
            } else {
                $payment->forceFill(['last_checked_at' => now()])->save();
                $this->log($payment, PaymentEvent::REFUND, note: 'refund_unconfirmed: '.$message);
            }

            if ($raise) {
                throw $e;
            }

            return $payment;
        }

        return $this->observe($payment->id, PaymentEvent::REFUND, new StatusResult(Payment::REFUNDED, 'refunded'));
    }

    /**
     * Calls the provider for a payment just stored. A definitive refusal
     * fails it; an unknown outcome leaves it pending for the reconciliation.
     */
    private function submit(Payment $payment, ?string $phone): void
    {
        try {
            $charge = $this->providers->gateway($payment->provider)->create($payment, $phone);
        } catch (PaymentGatewayException $e) {
            if ($e->definitive) {
                $this->observe($payment->id, PaymentEvent::SYSTEM, new StatusResult(Payment::FAILED, null, PaymentScrubber::text($e->getMessage())), ['note' => 'create_refused']);
            } else {
                $this->log($payment, PaymentEvent::SYSTEM, note: 'create_unconfirmed');
            }

            return;
        }

        $payment->forceFill([
            'provider_reference' => $charge->providerReference,
            'redirect_url' => $charge->redirectUrl,
            'provider_status' => $charge->providerStatus,
            'provider_data' => $charge->secrets === [] ? null : $charge->secrets,
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $input
     *
     * @throws ValidationException
     */
    private function guard(array $input, ?string $phone): void
    {
        $provider = (string) $input['provider'];
        $currency = (string) $input['currency'];
        $amount = (int) $input['amount'];

        if (! PaymentProviders::exists($provider) || ! $this->providers->isEnabled($provider)) {
            throw ValidationException::withMessages(['provider' => [__('payments.provider_disabled')]]);
        }

        $gateway = $this->providers->gateway($provider);

        if (! $gateway->configured()) {
            throw ValidationException::withMessages(['provider' => [__('payments.provider_not_configured')]]);
        }

        if (! in_array($currency, $gateway->currencies(), true)) {
            throw ValidationException::withMessages(['currency' => [__('payments.currency_not_supported')]]);
        }

        if ($gateway->requiresPhone() && ($phone === null || strlen($phone) < 8 || strlen($phone) > 15)) {
            throw ValidationException::withMessages(['phone' => [__('payments.phone_required')]]);
        }

        $limits = $this->providers->limits($provider, $currency);

        if ($amount < max(1, $limits['min'])) {
            throw ValidationException::withMessages(['amount' => [__('payments.amount_too_low', ['min' => PaymentMoney::format(max(1, $limits['min']), $currency)])]]);
        }

        if ($limits['max'] > 0 && $amount > $limits['max']) {
            throw ValidationException::withMessages(['amount' => [__('payments.amount_too_high', ['max' => PaymentMoney::format($limits['max'], $currency)])]]);
        }
    }

    private function existing(User $user, string $key): ?Payment
    {
        return Payment::query()->where('user_id', $user->getKey())->where('idempotency_key', $key)->first();
    }

    /**
     * @return array{payment: Payment, replayed: bool}
     *
     * @throws PaymentConflict
     */
    private function replay(Payment $existing, string $hash): array
    {
        if (! hash_equals($existing->request_hash, $hash)) {
            throw new PaymentConflict('This Idempotency-Key was already used with another request.');
        }

        return ['payment' => $existing, 'replayed' => true];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  ?array<string, mixed>  $metadata
     */
    private function fingerprint(array $input, ?string $phone, ?array $metadata): string
    {
        return hash('sha256', (string) json_encode([
            (string) $input['provider'],
            (int) $input['amount'],
            (string) $input['currency'],
            $phone,
            isset($input['description']) ? (string) $input['description'] : null,
            $metadata === null ? null : $this->sorted($metadata),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private function sorted(array $value): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->sorted($item);
            }
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    private function mismatch(Payment $payment, StatusResult|WebhookEnvelope $seen): bool
    {
        if ($seen->amountUnreadable) {
            return true;
        }

        if ($seen->amount === null) {
            return false;
        }

        return $seen->amount !== $payment->amount || ($seen->currency !== null && $seen->currency !== $payment->currency);
    }

    private function log(Payment $payment, string $type, ?string $signature = null, ?string $externalId = null, ?string $from = null, ?string $to = null, ?string $providerStatus = null, ?string $note = null): void
    {
        PaymentEvent::create([
            'payment_id' => $payment->id,
            'provider' => $payment->provider,
            'type' => $type,
            'external_id' => $externalId,
            'signature' => $signature,
            'from_status' => $from,
            'to_status' => $to,
            'provider_status' => $providerStatus,
            'note' => PaymentScrubber::clip($note, 200),
        ]);
    }
}
