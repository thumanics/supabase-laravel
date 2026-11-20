<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Payments\PaymentMoney;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A mobile money payment. Amount in the minor unit of the currency. Only a
 * verified webhook or a provider status query moves it to `succeeded`
 * (App\Services\Payments\PaymentService). The payer's number is only kept
 * masked; the provider tokens are encrypted and never serialised.
 *
 * @property string $id
 * @property ?int $user_id
 * @property string $provider
 * @property string $status
 * @property int $amount
 * @property string $currency
 * @property ?string $description
 * @property ?array<string, mixed> $metadata
 * @property string $idempotency_key
 * @property string $request_hash
 * @property string $reference
 * @property ?string $provider_reference
 * @property ?string $provider_status
 * @property ?array<string, string> $provider_data
 * @property ?string $redirect_url
 * @property ?string $phone_masked
 * @property ?string $failure_reason
 * @property ?Carbon $paid_at
 * @property ?Carbon $last_checked_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class Payment extends Model
{
    use HasUuids;

    public const PENDING = 'pending';

    public const SUCCEEDED = 'succeeded';

    public const FAILED = 'failed';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    public const REFUNDING = 'refunding';

    public const REFUNDED = 'refunded';

    /** @var list<string> */
    public const STATUSES = [self::PENDING, self::SUCCEEDED, self::FAILED, self::CANCELLED, self::EXPIRED, self::REFUNDING, self::REFUNDED];

    /**
     * The columns an account may select under RLS (config/rls.php, migration
     * create_payments_tables): never provider_data, request_hash, idempotency_key.
     *
     * @var list<string>
     */
    public const USER_COLUMNS = [
        'id', 'user_id', 'provider', 'status', 'amount', 'currency', 'description', 'metadata', 'reference',
        'provider_reference', 'provider_status', 'redirect_url', 'phone_masked', 'failure_reason',
        'paid_at', 'last_checked_at', 'created_at', 'updated_at',
    ];

    protected $table = 'payments';

    protected $guarded = [];

    /** @var list<string> */
    protected $hidden = ['provider_data', 'request_hash', 'idempotency_key'];

    /**
     * Version 4, as MTN asks of its X-Reference-Id.
     */
    public function newUniqueId(): string
    {
        return (string) Str::uuid();
    }

    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'metadata' => 'array',
            'provider_data' => 'encrypted:array',
            'paid_at' => 'datetime',
            'last_checked_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<PaymentEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(PaymentEvent::class)->orderBy('id');
    }

    public function isFinal(): bool
    {
        return $this->status !== self::PENDING;
    }

    /**
     * What an application sees: no token, no number, no internal key.
     *
     * @return array<string, mixed>
     */
    public function toApi(): array
    {
        $action = null;

        if ($this->status === self::PENDING) {
            $action = $this->redirect_url !== null
                ? ['type' => 'redirect', 'url' => $this->redirect_url]
                : ($this->provider === 'mtn_momo' ? ['type' => 'approve_on_phone', 'url' => null] : null);
        }

        return [
            'id' => $this->id,
            'provider' => $this->provider,
            'status' => $this->status,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'amount_display' => PaymentMoney::format($this->amount, $this->currency),
            'description' => $this->description,
            'metadata' => $this->metadata ?? new \stdClass,
            'reference' => $this->reference,
            'phone' => $this->phone_masked,
            'next_action' => $action,
            'failure_reason' => $this->failure_reason,
            'created_at' => $this->created_at?->toIso8601String(),
            'paid_at' => $this->paid_at?->toIso8601String(),
        ];
    }
}
