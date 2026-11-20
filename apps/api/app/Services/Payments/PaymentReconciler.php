<?php

declare(strict_types=1);

namespace App\Services\Payments;

use App\Models\Payment;
use App\Models\PaymentEvent;

/**
 * Catches what the webhooks missed: asks the provider about the payments
 * pending for more than `$minAgeMinutes`, and expires the ones past the TTL
 * (payments.ttl_minutes) that the provider still does not report as paid.
 * It also asks again about the payments that expired in the last 24 hours
 * (a webhook lost for a payment that was in fact paid: the provider's word
 * brings it to `succeeded`), at most once an hour each, and settles the
 * refunds left `refunding` by an unknown outcome.
 */
class PaymentReconciler
{
    public const MIN_AGE_MINUTES = 2;

    public const BATCH = 200;

    public const EXPIRED_WINDOW_HOURS = 24;

    public const EXPIRED_RECHECK_MINUTES = 60;

    public const EXPIRED_BATCH = 100;

    public function __construct(private readonly PaymentService $payments) {}

    /**
     * @return array{checked: int, changed: int, expired: int, rechecked: int, refunds: int}
     */
    public function run(): array
    {
        $ttl = max(1, (int) config('payments.ttl_minutes', 30));
        $report = ['checked' => 0, 'changed' => 0, 'expired' => 0, 'rechecked' => 0, 'refunds' => 0];

        $pending = Payment::query()
            ->where('status', Payment::PENDING)
            ->where('created_at', '<=', now()->subMinutes(self::MIN_AGE_MINUTES))
            ->orderBy('created_at')
            ->limit(self::BATCH)
            ->get();

        foreach ($pending as $payment) {
            $report['checked']++;
            $pastTtl = $payment->created_at !== null && $payment->created_at->lte(now()->subMinutes($ttl));
            $asked = $this->askable($payment);
            $after = $asked ? $this->payments->refresh($payment) : $payment;

            if ($after->status !== Payment::PENDING) {
                $report['changed']++;

                continue;
            }

            // The newest event: `events()` is ordered ascending, so it is reordered here.
            $unreachable = $asked && str_starts_with(
                (string) PaymentEvent::query()->where('payment_id', $after->id)->orderByDesc('id')->value('note'),
                'status_failed',
            );

            if ($pastTtl && (! $unreachable || $payment->created_at->lte(now()->subMinutes($ttl * 2)))) {
                $this->payments->expire($after);
                $report['expired']++;
            }
        }

        $this->recheckExpired($report);
        $this->settleRefunds($report);

        PaymentEvent::query()->whereNull('payment_id')->where('created_at', '<', now()->subDays(30))->delete();

        return $report;
    }

    /**
     * @param  array{checked: int, changed: int, expired: int, rechecked: int, refunds: int}  $report
     */
    private function recheckExpired(array &$report): void
    {
        $ttl = max(1, (int) config('payments.ttl_minutes', 30));

        $expired = Payment::query()
            ->where('status', Payment::EXPIRED)
            ->where('created_at', '>=', now()->subHours(self::EXPIRED_WINDOW_HOURS)->subMinutes($ttl * 2))
            ->where(fn ($query) => $query->whereNull('last_checked_at')->orWhere('last_checked_at', '<=', now()->subMinutes(self::EXPIRED_RECHECK_MINUTES)))
            ->orderBy('last_checked_at')
            ->limit(self::EXPIRED_BATCH)
            ->get();

        foreach ($expired as $payment) {
            if (! $this->askable($payment)) {
                continue;
            }

            $report['rechecked']++;

            if ($this->payments->refresh($payment)->status !== Payment::EXPIRED) {
                $report['changed']++;
            }
        }
    }

    /**
     * @param  array{checked: int, changed: int, expired: int, rechecked: int, refunds: int}  $report
     */
    private function settleRefunds(array &$report): void
    {
        $refunding = Payment::query()
            ->where('status', Payment::REFUNDING)
            ->where('updated_at', '<=', now()->subMinutes(self::MIN_AGE_MINUTES))
            ->orderBy('updated_at')
            ->limit(self::BATCH)
            ->get();

        foreach ($refunding as $payment) {
            if ($this->payments->refresh($payment)->status !== Payment::REFUNDING) {
                $report['refunds']++;
            }
        }
    }

    /**
     * A payment the provider can have heard of.
     */
    private function askable(Payment $payment): bool
    {
        return PaymentProviders::exists($payment->provider)
            && ($payment->provider_reference !== null || $payment->provider === PaymentProviders::MTN_MOMO);
    }
}
