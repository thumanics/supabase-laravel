<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One line of the append-only log of a payment (webhook, poll, status change).
 * Never an update (a trigger refuses it); no secret, no body, no number.
 *
 * @property int $id
 * @property ?string $payment_id
 * @property string $provider
 * @property string $type
 * @property ?string $external_id
 * @property ?string $signature
 * @property ?string $from_status
 * @property ?string $to_status
 * @property ?string $provider_status
 * @property ?string $note
 * @property ?Carbon $created_at
 */
class PaymentEvent extends Model
{
    public const UPDATED_AT = null;

    public const CREATED = 'created';

    public const WEBHOOK = 'webhook';

    public const POLL = 'poll';

    public const SYSTEM = 'system';

    public const REFUND = 'refund';

    public const VALID = 'valid';

    public const INVALID = 'invalid';

    public const STALE = 'stale';

    public const MISSING = 'missing';

    public const UNSIGNED = 'none';

    protected $table = 'payment_events';

    protected $guarded = [];

    /**
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
