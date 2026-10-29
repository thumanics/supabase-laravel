<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use SupabaseLaravel\Webhooks\Models\Webhook;

/**
 * A webhook for the admin API. The secret is shown once, in the answer of
 * the request that set it (creation, or an update carrying `secret`), and
 * never again.
 */
class WebhookResource extends JsonResource
{
    private bool $revealSecret = false;

    public static function revealing(Webhook $webhook): self
    {
        $resource = new self($webhook);
        $resource->revealSecret = true;

        return $resource;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Webhook $webhook */
        $webhook = $this->resource;

        return [
            'id' => $webhook->id,
            'name' => $webhook->name,
            'table' => $webhook->table_name,
            'events' => $webhook->events,
            'url' => $webhook->url,
            'enabled' => $webhook->enabled,
            'headers' => $webhook->headers,
            'timeout_seconds' => $webhook->timeout_seconds,
            'secret' => $this->when($this->revealSecret, static fn (): string => $webhook->secret),
            'created_at' => $webhook->created_at?->toISOString(),
            'updated_at' => $webhook->updated_at?->toISOString(),
        ];
    }
}
