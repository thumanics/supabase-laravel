<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Actions;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\ConnectionResolverInterface;
use InvalidArgumentException;
use SupabaseLaravel\Webhooks\Data\WebhookData;
use SupabaseLaravel\Webhooks\Models\Webhook;

class CreateWebhook
{
    public function __construct(protected ConnectionResolverInterface $db) {}

    /**
     * Creates the webhook; without a secret in the input, a random 32-byte
     * one (hex) is generated. Returns the model with the secret readable,
     * to be shown once.
     */
    public function handle(WebhookData $data, ?Authenticatable $actor = null): Webhook
    {
        if ($data->name === null || $data->table === null || $data->events === null || $data->url === null) {
            throw new InvalidArgumentException('A webhook needs a name, a table, events and a URL.');
        }

        return $this->db->connection()->transaction(function () use ($data, $actor): Webhook {
            $webhook = new Webhook;
            $webhook->forceFill([
                'name' => $data->name,
                'table_name' => $data->table,
                'events' => $data->events,
                'url' => $data->url,
                'secret' => $data->secret ?? self::generateSecret(),
                'enabled' => $data->enabled ?? true,
                'headers' => $data->headers === [] ? null : $data->headers,
                'timeout_seconds' => $data->timeoutSeconds,
                'created_by' => $actor === null ? null : (int) $actor->getAuthIdentifier(),
            ])->save();

            return $webhook;
        });
    }

    public static function generateSecret(): string
    {
        return bin2hex(random_bytes(32));
    }
}
