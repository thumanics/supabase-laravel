<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Delivery;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Support\Str;
use SupabaseLaravel\Realtime\Contracts\ChangeConsumer;
use SupabaseLaravel\Realtime\Outbox\OutboxEntry;
use SupabaseLaravel\Realtime\Publications\Publication;
use SupabaseLaravel\Webhooks\Jobs\DeliverWebhook;
use SupabaseLaravel\Webhooks\Models\Webhook;
use SupabaseLaravel\Webhooks\Models\WebhookDelivery;

/**
 * Second consumer of the realtime outbox: for every change of a published
 * table, each enabled webhook of that table listening to the event gets
 * a pending delivery row and a queued job, dispatched after the claiming
 * transaction commits (an entry claimed then rolled back leaves nothing).
 *
 * Only committed changes ever reach the outbox (the capture trigger runs in
 * the writer's transaction), so a rolled back write fires no webhook, as
 * with Supabase's trigger-based hooks.
 */
class ChangeWebhookConsumer implements ChangeConsumer
{
    /** @var array<string, array<int, Webhook>> enabled webhooks per table, for one drain pass */
    private array $webhooks = [];

    public function __construct(protected Repository $config) {}

    public function consume(OutboxEntry $entry, Publication $publication): void
    {
        if (! (bool) $this->config->get('webhooks.enabled', true)) {
            return;
        }

        foreach ($this->webhooksOf($entry->table) as $webhook) {
            if (! $webhook->listensTo($entry->operation)) {
                continue;
            }

            $delivery = new WebhookDelivery;
            $delivery->forceFill([
                'webhook_id' => $webhook->id,
                'event_id' => (string) Str::uuid(),
                'outbox_id' => $entry->id,
                'attempt' => 1,
                'manual' => false,
                'event_type' => $entry->operation,
                'table_name' => $entry->table,
                'payload' => WebhookPayload::fromEntry($entry),
                'status' => WebhookDelivery::PENDING,
                'scheduled_at' => now(),
                'created_at' => now(),
            ])->save();

            DeliverWebhook::dispatch($delivery->id)->afterCommit();
        }
    }

    public function flush(): void
    {
        $this->webhooks = [];
    }

    /**
     * @return array<int, Webhook>
     */
    protected function webhooksOf(string $table): array
    {
        return $this->webhooks[$table] ??= Webhook::query()
            ->where('table_name', $table)
            ->where('enabled', true)
            ->orderBy('id')
            ->get()
            ->all();
    }
}
