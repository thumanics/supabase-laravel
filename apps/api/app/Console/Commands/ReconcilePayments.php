<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Payments\PaymentReconciler;
use App\Services\Studio\PlatformFeatures;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Asks the providers about the payments still pending and expires the ones
 * past the TTL. Every 5 minutes (routes/console.php); does nothing while the
 * payments brick is off.
 */
class ReconcilePayments extends Command
{
    protected $signature = 'payments:reconcile';

    protected $description = 'Reconcile pending mobile money payments with the providers';

    public function handle(PaymentReconciler $reconciler, PlatformFeatures $features): int
    {
        if (! Schema::hasTable('payments') || ! $features->enabled('payments')) {
            return self::SUCCESS;
        }

        $report = $reconciler->run();

        $this->components->info("{$report['checked']} payment(s) checked, {$report['changed']} updated, {$report['expired']} expired.");

        return self::SUCCESS;
    }
}
