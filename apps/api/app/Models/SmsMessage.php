<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One text message of Studio > SMS. The number is only kept masked
 * (`+33*******78`) and as a keyed hash; the body of a sign-in code is never
 * stored.
 *
 * @property string $id
 * @property string $provider
 * @property string $recipient_masked
 * @property string $recipient_hash
 * @property string $purpose
 * @property string $status
 * @property ?string $provider_message_id
 * @property ?string $body
 * @property ?string $error
 * @property int $attempts
 * @property ?Carbon $sent_at
 * @property ?Carbon $delivered_at
 * @property ?Carbon $failed_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class SmsMessage extends Model
{
    use HasUuids;

    public const QUEUED = 'queued';

    public const SENT = 'sent';

    public const DELIVERED = 'delivered';

    public const FAILED = 'failed';

    /** @var list<string> */
    public const STATUSES = [self::QUEUED, self::SENT, self::DELIVERED, self::FAILED];

    public const OTP = 'otp';

    public const ALERT = 'alert';

    public const TEST = 'test';

    public const OTHER = 'other';

    /** @var list<string> */
    public const PURPOSES = [self::OTP, self::ALERT, self::TEST, self::OTHER];

    protected $table = 'sms_messages';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'sent_at' => 'datetime',
            'delivered_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    /**
     * The keyed hash a number is looked up by (the number itself is not kept).
     */
    public static function hashOf(string $phone): string
    {
        return hash_hmac('sha256', $phone, (string) config('app.key'));
    }

    /**
     * `+33612345678` becomes `+33*******78`: the start and the last two digits.
     */
    public static function mask(string $phone): string
    {
        $length = strlen($phone);

        if ($length <= 6) {
            return str_repeat('*', $length);
        }

        return substr($phone, 0, 3).str_repeat('*', $length - 5).substr($phone, -2);
    }

    /**
     * @param  Builder<SmsMessage>  $query
     * @return Builder<SmsMessage>
     */
    public function scopeSince(Builder $query, Carbon $at): Builder
    {
        return $query->where('created_at', '>=', $at);
    }
}
