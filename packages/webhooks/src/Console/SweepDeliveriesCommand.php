<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use SupabaseLaravel\Webhooks\Jobs\DeliverWebhook;
use SupabaseLaravel\Webhooks\Models\WebhookDelivery;

/**
 * Re-queue the `pending` deliveries nobody attempted: `DeliverWebhook`
 * runs once (tries = 1), so a worker killed mid-attempt, a lost queue
 * entry or a flushed Redis leaves the row pending for ever. A row whose
 * `scheduled_at` is older than `webhooks.delivery.stale_after` minutes
 * gets a new job; the deliverer skips rows that are no longer pending,
 * so a late original job is harmless.
 */
class SweepDeliveriesCommand extends Command
{
    protected $signature = 'webhooks:sweep {--minutes= : Override webhooks.delivery.stale_after}';

    protected $description = 'Re-queue the pending webhook deliveries whose job was lost';

    public function handle(): int
    {
        $minutes = $this->option('minutes');
        $minutes = is_numeric($minutes) ? (int) $minutes : (int) config('webhooks.delivery.stale_after', 15);
        $before = Carbon::now()->subMinutes(max(1, $minutes));

        $ids = WebhookDelivery::query()
            ->where('status', WebhookDelivery::PENDING)
            ->where('scheduled_at', '<', $before->format('Y-m-d H:i:sP'))
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            DeliverWebhook::dispatch((int) $id);
        }

        $this->info("{$ids->count()} pending delivery(ies) re-queued.");

        return self::SUCCESS;
    }
}
