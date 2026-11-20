<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Models\Accounting\Account;
use App\Models\Accounting\Entry;
use App\Models\Payment;
use App\Models\PaymentEvent;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Books the mobile money payments in the MM journal.
 *
 * Succeeded:  debit the treasury account of the provider (5511 Wave, 5512
 *             Orange Money, 5513 MTN MoMo), credit the customer account 411
 *             (or the account of metadata.accounting_account, or the account
 *             set in Règles). A fee the payment declares in metadata.fee
 *             (minor units) is debited to 631 and credited to the treasury.
 * Refunded:   the reversing entry of the payment entry (contre-passation).
 *
 * A source gives one entry per kind (unique source_type, source_id,
 * source_kind): the listener, the backfill and a replay are idempotent.
 */
class PaymentPoster
{
    public const SOURCE = 'payment';

    public const PAID = 'payment';

    public const REFUND = 'refund';

    public function __construct(
        private readonly AccountingSettings $settings,
        private readonly EntryService $entries,
        private readonly FiscalCalendar $calendar,
    ) {}

    /**
     * Brings the books in line with the payment: what its status calls for is
     * booked once. Returns the kinds created ("payment", "refund").
     *
     * @return list<string>
     *
     * @throws AccountingException
     */
    public function post(Payment $payment): array
    {
        $config = (array) $this->settings->get('payments');

        if (! (bool) ($config['enabled'] ?? true)) {
            return [];
        }

        $created = [];

        if (in_array($payment->status, [Payment::SUCCEEDED, Payment::REFUNDING, Payment::REFUNDED], true)
            && $this->book($payment, self::PAID, $config) !== null) {
            $created[] = self::PAID;
        }

        if ($payment->status === Payment::REFUNDED && $this->book($payment, self::REFUND, $config) !== null) {
            $created[] = self::REFUND;
        }

        return $created;
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function book(Payment $payment, string $kind, array $config): ?Entry
    {
        $exists = Entry::query()->where('source_type', self::SOURCE)->where('source_id', $payment->id)->where('source_kind', $kind)->exists();

        if ($exists) {
            return null;
        }

        try {
            return DB::transaction(fn (): Entry => $kind === self::PAID ? $this->bookPayment($payment, $config) : $this->bookRefund($payment, $config));
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function bookPayment(Payment $payment, array $config): Entry
    {
        $provider = $payment->provider;
        $treasury = (string) (((array) ($config['treasury'] ?? []))[$provider] ?? '');
        $credit = (string) ($config['credit_account'] ?? '411');
        $override = $payment->metadata['accounting_account'] ?? null;

        if (is_string($override) && preg_match(Account::NUMBER_PATTERN, $override) === 1 && Account::query()->where('number', $override)->where('active', true)->exists()) {
            $credit = $override;
        }

        $reference = $payment->reference;
        $third = $payment->user_id !== null && str_starts_with($credit, '41') ? 'U'.$payment->user_id : null;
        $label = 'Paiement '.$this->providerLabel($provider).' '.$reference;

        $lines = [
            ['account' => $treasury, 'debit' => $payment->amount, 'credit' => 0, 'label' => $label],
            ['account' => $credit, 'debit' => 0, 'credit' => $payment->amount, 'label' => $label, 'third_party' => $third],
        ];

        $fee = $payment->metadata['fee'] ?? null;

        if (is_int($fee) && $fee > 0 && $fee < $payment->amount) {
            $lines[] = ['account' => (string) ($config['fee_account'] ?? '631'), 'debit' => $fee, 'credit' => 0, 'label' => 'Frais '.$this->providerLabel($provider).' '.$reference];
            $lines[] = ['account' => $treasury, 'debit' => 0, 'credit' => $fee, 'label' => 'Frais '.$this->providerLabel($provider).' '.$reference];
        }

        $date = $this->calendar->postingDate($this->localDate($payment->paid_at ?? $payment->created_at ?? now()));

        return $this->entries->create([
            'journal' => (string) ($config['journal'] ?? 'MM'),
            'date' => $date,
            'label' => $label,
            'piece_ref' => $reference,
            'currency' => $payment->currency,
            'source' => [self::SOURCE, $payment->id, self::PAID],
        ], $lines, null, true);
    }

    /**
     * @param  array<string, mixed>  $config
     */
    private function bookRefund(Payment $payment, array $config): Entry
    {
        $original = Entry::query()->where('source_type', self::SOURCE)->where('source_id', $payment->id)->where('source_kind', self::PAID)->first()
            ?? $this->bookPayment($payment, $config);

        $refundedAt = PaymentEvent::query()->where('payment_id', $payment->id)->where('to_status', Payment::REFUNDED)->latest('id')->value('created_at');
        $date = $this->calendar->postingDate($this->localDate($refundedAt !== null ? Carbon::parse((string) $refundedAt) : ($payment->updated_at ?? now())));

        if ($date->lt($original->entry_date)) {
            $date = $original->entry_date->copy();
        }

        return $this->entries->reverse(
            $original,
            $date,
            null,
            [self::SOURCE, $payment->id, self::REFUND],
            'Remboursement '.$this->providerLabel($payment->provider).' '.$payment->reference,
        );
    }

    private function localDate(Carbon $moment): Carbon
    {
        $local = $moment->copy()->timezone((string) config('app.timezone', 'UTC'));

        return Carbon::create($local->year, $local->month, $local->day)->startOfDay();
    }

    private function providerLabel(string $provider): string
    {
        return match ($provider) {
            'wave' => 'Wave',
            'orange_money' => 'Orange Money',
            'mtn_momo' => 'MTN MoMo',
            default => $provider,
        };
    }
}
