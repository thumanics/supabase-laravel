<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use SupabaseLaravel\Webhooks\Delivery\WebhookDeliverer;

/**
 * One HTTP attempt of a delivery row. Retries are rows and delayed jobs
 * scheduled by the deliverer, never queue retries (tries = 1), so an
 * attempt is recorded exactly once in the history.
 */
class DeliverWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $deliveryId)
    {
        $this->onQueue((string) config('webhooks.delivery.queue', 'webhooks'));

        $connection = config('webhooks.delivery.connection');

        if (is_string($connection) && $connection !== '') {
            $this->onConnection($connection);
        }
    }

    public function handle(WebhookDeliverer $deliverer): void
    {
        $deliverer->deliver($this->deliveryId);
    }
}
