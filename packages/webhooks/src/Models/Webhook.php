<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A database webhook: a published table, the events it fires on, the
 * target URL and the HMAC secret (encrypted at rest).
 *
 * @property int $id
 * @property string $name
 * @property string $table_name
 * @property list<string> $events
 * @property string $url
 * @property string $secret
 * @property bool $enabled
 * @property array<string, string>|null $headers
 * @property int|null $timeout_seconds
 * @property int|null $created_by
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class Webhook extends Model
{
    public const EVENTS = ['insert', 'update', 'delete'];

    protected $guarded = [];

    /**
     * With the UTC offset: the columns are timestamptz and the session time
     * zone of the server is not necessarily UTC.
     */
    protected $dateFormat = 'Y-m-d H:i:sO';

    protected $hidden = ['secret'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'events' => 'array',
            'headers' => 'array',
            'enabled' => 'boolean',
            'secret' => 'encrypted',
            'timeout_seconds' => 'integer',
            'created_by' => 'integer',
        ];
    }

    public function getTable(): string
    {
        return (string) config('webhooks.tables.webhooks', 'webhooks');
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'webhook_id');
    }

    /**
     * @param  string  $operation  INSERT, UPDATE or DELETE (any case)
     */
    public function listensTo(string $operation): bool
    {
        return in_array(strtolower($operation), $this->events, true);
    }

    /**
     * @return array<string, string>
     */
    public function customHeaders(): array
    {
        $headers = [];

        foreach ($this->headers ?? [] as $name => $value) {
            $headers[(string) $name] = (string) $value;
        }

        return $headers;
    }
}
