<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Actions;

use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use SupabaseLaravel\Webhooks\Jobs\DeliverWebhook;
use SupabaseLaravel\Webhooks\Models\Webhook;
use SupabaseLaravel\Webhooks\Models\WebhookDelivery;

class SendTestDelivery
{
    public function __construct(protected ConnectionResolverInterface $db) {}

    /**
     * Sends a sample payload to the endpoint, now, so an administrator can
     * check the URL, the secret and the signature before a real change
     * happens. Same envelope as a real delivery
     * (https://supabase.com/docs/guides/database/webhooks#payload) with the
     * first event of the webhook as `type`, no row (`record` only says it is
     * a test) and an extra `test: true`. It is a manual attempt: recorded in
     * the history, never retried automatically; like any delivery it is
     * refused (failed, "The webhook is disabled.") while the webhook is off.
     */
    public function handle(Webhook $webhook): WebhookDelivery
    {
        return $this->db->connection()->transaction(function () use ($webhook): WebhookDelivery {
            $type = strtoupper((string) ($webhook->events[0] ?? 'insert'));
            $now = Carbon::now();

            $delivery = new WebhookDelivery;
            $delivery->forceFill([
                'webhook_id' => $webhook->id,
                'event_id' => (string) Str::uuid(),
                'outbox_id' => null,
                'attempt' => 1,
                'manual' => true,
                'event_type' => $type,
                'table_name' => $webhook->table_name,
                'payload' => [
                    'type' => $type,
                    'table' => $webhook->table_name,
                    'schema' => 'public',
                    'record' => ['webhook_test' => true, 'sent_at' => $now->toIso8601String()],
                    'old_record' => null,
                    'test' => true,
                ],
                'status' => WebhookDelivery::PENDING,
                'scheduled_at' => $now,
                'created_at' => $now,
            ])->save();

            DeliverWebhook::dispatch($delivery->id)->afterCommit();

            return $delivery;
        })->refresh();
    }
}
