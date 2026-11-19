<?php

declare(strict_types=1);

namespace App\Services\Sms;

use App\Models\SmsMessage;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Applies a delivery report of a provider to the log. Idempotent and safe
 * against reports that arrive out of order: a status only moves forward
 * (queued, sent, delivered); `delivered` is final, `failed` only follows a
 * message that was not delivered.
 */
class SmsDeliveryReports
{
    private const RANK = [
        SmsMessage::QUEUED => 0,
        SmsMessage::SENT => 1,
        SmsMessage::DELIVERED => 2,
    ];

    public function __construct(private readonly SmsDispatcher $dispatcher) {}

    /**
     * @param  string  $status  one of SmsMessage::SENT, DELIVERED, FAILED
     * @return bool whether a message of the log matched
     */
    public function apply(string $provider, string $providerMessageId, string $status, ?string $at = null, ?string $reason = null): bool
    {
        $message = SmsMessage::query()
            ->where('provider', $provider)
            ->where('provider_message_id', $providerMessageId)
            ->first();

        if ($message === null) {
            return false;
        }

        $when = $this->time($at);

        if ($status === SmsMessage::FAILED) {
            if ($message->status === SmsMessage::DELIVERED || $message->status === SmsMessage::FAILED) {
                return true;
            }

            $message->forceFill([
                'status' => SmsMessage::FAILED,
                'failed_at' => $when,
                'error' => $this->dispatcher->scrub($reason !== null && $reason !== '' ? $reason : 'failed'),
            ])->save();

            return true;
        }

        if (! isset(self::RANK[$status])) {
            return true;
        }

        // A late `sent` never revives a failed message; a `delivered` does (the phone knows best).
        if ($message->status === SmsMessage::FAILED ? $status !== SmsMessage::DELIVERED : self::RANK[$message->status] >= self::RANK[$status]) {
            return true;
        }

        $values = ['status' => $status];

        if ($status === SmsMessage::SENT) {
            $values['sent_at'] = $message->sent_at ?? $when;
        } else {
            $values['delivered_at'] = $when;
            $values['sent_at'] = $message->sent_at ?? $when;
            $values['failed_at'] = null;
            $values['error'] = null;
        }

        $message->forceFill($values)->save();

        return true;
    }

    private function time(?string $at): Carbon
    {
        try {
            return $at === null || $at === '' ? now() : Carbon::parse($at);
        } catch (Throwable) {
            return now();
        }
    }
}
