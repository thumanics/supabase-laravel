<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use SupabaseLaravel\Webhooks\Models\WebhookDelivery;

/**
 * One attempt of the delivery history; the payload and the answer body
 * only on a single delivery (`show`, replay), not in the listing.
 */
class WebhookDeliveryResource extends JsonResource
{
    private bool $detailed = false;

    public static function detailed(WebhookDelivery $delivery): self
    {
        $resource = new self($delivery);
        $resource->detailed = true;

        return $resource;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var WebhookDelivery $delivery */
        $delivery = $this->resource;

        return [
            'id' => $delivery->id,
            'webhook_id' => $delivery->webhook_id,
            'event_id' => $delivery->event_id,
            'attempt' => $delivery->attempt,
            'manual' => $delivery->manual,
            'type' => $delivery->event_type,
            'table' => $delivery->table_name,
            'status' => $delivery->status,
            'response_status' => $delivery->response_status,
            'error' => $delivery->error,
            'duration_ms' => $delivery->duration_ms,
            'scheduled_at' => $delivery->scheduled_at->toISOString(),
            'completed_at' => $delivery->completed_at?->toISOString(),
            'created_at' => $delivery->created_at->toISOString(),
            'payload' => $this->when($this->detailed, static fn (): array => $delivery->payload),
            'response_body' => $this->when($this->detailed, static fn (): ?string => $delivery->response_body),
        ];
    }
}
