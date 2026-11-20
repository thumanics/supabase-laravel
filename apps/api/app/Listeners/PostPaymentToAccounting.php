<?php

declare(strict_types=1);

namespace App\Listeners;

use App\Events\PaymentStatusChanged;
use App\Models\Payment;
use App\Services\Accounting\AccountingException;
use App\Services\Accounting\PaymentPoster;
use App\Services\Studio\PlatformFeatures;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * A payment that succeeded or was refunded is booked in the MM journal. Queued
 * after the commit of the payment transaction: a failure here (closed period,
 * unknown account) never touches the payment. Whatever was missed is caught by
 * `php artisan accounting:generate`.
 */
class PostPaymentToAccounting implements ShouldQueue
{
    public bool $afterCommit = true;

    public int $tries = 3;

    public function handle(PaymentStatusChanged $event): void
    {
        $features = app(PlatformFeatures::class);
        $poster = app(PaymentPoster::class);

        if (! in_array($event->status, [Payment::SUCCEEDED, Payment::REFUNDED], true)
            || ! Schema::hasTable('accounting_entries') || ! $features->enabled('accounting')) {
            return;
        }

        $payment = Payment::query()->find($event->paymentId);

        if ($payment === null) {
            return;
        }

        try {
            $poster->post($payment);
        } catch (AccountingException $e) {
            Log::warning('Payment not booked in the accounts.', ['payment' => $payment->id, 'reason' => $e->reason]);
        } catch (Throwable $e) {
            Log::error('Payment accounting failed.', ['payment' => $payment->id, 'error' => $e::class]);

            throw $e;
        }
    }
}
