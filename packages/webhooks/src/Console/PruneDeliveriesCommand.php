<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use SupabaseLaravel\Webhooks\Models\WebhookDelivery;

/**
 * Delete the finished deliveries older than the retention
 * (webhooks.delivery.retention_days); pending rows are never touched.
 */
class PruneDeliveriesCommand extends Command
{
    protected $signature = 'webhooks:prune {--days= : Override webhooks.delivery.retention_days}';

    protected $description = 'Delete the webhook deliveries older than the retention';

    public function handle(): int
    {
        $days = $this->option('days');
        $days = is_numeric($days) ? (int) $days : (int) config('webhooks.delivery.retention_days', 30);

        $deleted = WebhookDelivery::query()
            ->where('status', '!=', WebhookDelivery::PENDING)
            ->where('created_at', '<', Carbon::now()->subDays(max(0, $days))->format('Y-m-d H:i:sP'))
            ->delete();

        $this->info("{$deleted} delivery(ies) deleted.");

        return self::SUCCESS;
    }
}
