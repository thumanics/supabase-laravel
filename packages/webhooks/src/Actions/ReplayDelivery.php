<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Actions;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Carbon;
use SupabaseLaravel\Webhooks\Jobs\DeliverWebhook;
use SupabaseLaravel\Webhooks\Models\WebhookDelivery;

class ReplayDelivery
{
    public function __construct(protected ConnectionResolverInterface $db) {}

    /**
     * Sends the same payload again, now, as a new manual attempt (same
     * event id, attempt number following the last one). A manual attempt
     * is not retried automatically.
     */
    public function handle(WebhookDelivery $delivery): WebhookDelivery
    {
        return $this->db->connection()->transaction(function () use ($delivery): WebhookDelivery {
            $last = (int) WebhookDelivery::query()->where('event_id', $delivery->event_id)->max('attempt');

            $replay = $delivery->replicate(['status', 'response_status', 'response_body', 'error', 'duration_ms', 'completed_at', 'created_at']);
            $replay->forceFill([
                'attempt' => $last + 1,
                'manual' => true,
                'status' => WebhookDelivery::PENDING,
                'scheduled_at' => Carbon::now(),
                'created_at' => Carbon::now(),
            ])->save();

            DeliverWebhook::dispatch($replay->id)->afterCommit();

            return $replay;
        })->refresh();
    }
}
