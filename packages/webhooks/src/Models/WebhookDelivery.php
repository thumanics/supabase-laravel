<?php

declare(strict_types=1);

namespace SupabaseLaravel\Webhooks\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One HTTP attempt of a webhook for one change. The attempts of the same
 * change share `event_id` (sent as X-Webhook-Id); `manual` marks a replay
 * asked by an administrator, which is never retried automatically.
 *
 * @property int $id
 * @property int $webhook_id
 * @property string $event_id
 * @property int|null $outbox_id
 * @property int $attempt
 * @property bool $manual
 * @property string $event_type
 * @property string $table_name
 * @property array<string, mixed> $payload
 * @property string $status
 * @property int|null $response_status
 * @property string|null $response_body
 * @property string|null $error
 * @property int|null $duration_ms
 * @property \Illuminate\Support\Carbon $scheduled_at
 * @property \Illuminate\Support\Carbon|null $completed_at
 * @property \Illuminate\Support\Carbon $created_at
 * @property-read Webhook $webhook
 */
class WebhookDelivery extends Model
{
    public const PENDING = 'pending';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const STATUSES = [self::PENDING, self::SUCCEEDED, self::FAILED];

    public const UPDATED_AT = null;

    protected $guarded = [];

    /**
     * With the UTC offset: the columns are timestamptz and the session time
     * zone of the server is not necessarily UTC.
     */
    protected $dateFormat = 'Y-m-d H:i:sO';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'manual' => 'boolean',
            'attempt' => 'integer',
            'outbox_id' => 'integer',
            'response_status' => 'integer',
            'duration_ms' => 'integer',
            'scheduled_at' => 'datetime',
            'completed_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function getTable(): string
    {
        return (string) config('webhooks.tables.deliveries', 'webhook_deliveries');
    }

    /**
     * @return BelongsTo<Webhook, $this>
     */
    public function webhook(): BelongsTo
    {
        return $this->belongsTo(Webhook::class, 'webhook_id');
    }

    public function isPending(): bool
    {
        return $this->status === self::PENDING;
    }
}
