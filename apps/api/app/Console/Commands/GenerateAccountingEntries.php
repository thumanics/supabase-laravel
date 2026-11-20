<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\Accounting\AccountingException;
use App\Services\Accounting\PaymentPoster;
use App\Services\Studio\PlatformFeatures;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Backfill of the payment entries: books every succeeded or refunded payment of
 * the period that has no entry yet (the listener does it as they happen; this
 * catches the payments made before the accounting was on, and the failures).
 * Idempotent: running it twice creates nothing the second time.
 */
class GenerateAccountingEntries extends Command
{
    protected $signature = 'accounting:generate {--from= : First day (YYYY-MM-DD) of the payments, on paid_at} {--to= : Last day (YYYY-MM-DD)}';

    protected $description = 'Book the mobile money payments of a period in the accounts (idempotent)';

    public function handle(PaymentPoster $poster, PlatformFeatures $features): int
    {
        if (! Schema::hasTable('accounting_entries') || ! Schema::hasTable('payments')) {
            $this->components->warn('The accounting tables are missing: run the migrations.');

            return self::FAILURE;
        }

        if (! $features->enabled('accounting')) {
            $this->components->warn('The accounting brick is off.');

            return self::SUCCESS;
        }

        $from = $this->date('from');
        $to = $this->date('to');

        if ($from === false || $to === false) {
            $this->components->error('Dates must be YYYY-MM-DD.');

            return self::FAILURE;
        }

        $booked = 0;
        $skipped = 0;

        Payment::query()
            ->whereIn('status', [Payment::SUCCEEDED, Payment::REFUNDING, Payment::REFUNDED])
            ->when($from !== null, fn ($q) => $q->where('paid_at', '>=', $from->copy()->startOfDay()->utc()))
            ->when($to !== null, fn ($q) => $q->where('paid_at', '<=', $to->copy()->endOfDay()->utc()))
            ->chunkById(200, function ($payments) use ($poster, &$booked, &$skipped): void {
                foreach ($payments as $payment) {
                    try {
                        $booked += count($poster->post($payment));
                    } catch (AccountingException $e) {
                        $skipped++;
                        $this->components->warn("Payment {$payment->reference} not booked: {$e->reason}");
                    }
                }
            });

        $this->components->info("{$booked} entry(ies) created, {$skipped} payment(s) skipped.");

        return self::SUCCESS;
    }

    private function date(string $option): Carbon|false|null
    {
        $value = $this->option($option);

        if ($value === null || $value === '') {
            return null;
        }

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $value) === 1 && strtotime((string) $value) !== false ? Carbon::parse((string) $value) : false;
    }
}
