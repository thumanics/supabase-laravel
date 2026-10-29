<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Actions;

use Illuminate\Database\ConnectionResolverInterface;
use SupabaseLaravel\Webhooks\Data\WebhookData;
use SupabaseLaravel\Webhooks\Models\Webhook;

class UpdateWebhook
{
    public function __construct(protected ConnectionResolverInterface $db) {}

    /**
     * Applies the given fields only (a field absent from the input keeps
     * its value; `headers: null` clears the custom headers).
     */
    public function handle(Webhook $webhook, WebhookData $data): Webhook
    {
        return $this->db->connection()->transaction(function () use ($webhook, $data): Webhook {
            $attributes = [];

            if ($data->name !== null) {
                $attributes['name'] = $data->name;
            }

            if ($data->table !== null) {
                $attributes['table_name'] = $data->table;
            }

            if ($data->events !== null) {
                $attributes['events'] = $data->events;
            }

            if ($data->url !== null) {
                $attributes['url'] = $data->url;
            }

            if ($data->secret !== null) {
                $attributes['secret'] = $data->secret;
            }

            if ($data->enabled !== null) {
                $attributes['enabled'] = $data->enabled;
            }

            if ($data->has('headers')) {
                $attributes['headers'] = $data->headers === null || $data->headers === [] ? null : $data->headers;
            }

            if ($data->has('timeout_seconds')) {
                $attributes['timeout_seconds'] = $data->timeoutSeconds;
            }

            $webhook->forceFill($attributes)->save();

            return $webhook;
        });
    }
}
