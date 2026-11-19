<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\SmsMessage;
use App\Services\Sms\SmsDispatcher;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use SupabaseLaravel\Auth\Exceptions\SmsDeliveryFailed;
use Throwable;

/**
 * Sends a queued text message (alerts and the like) through the providers in
 * order. A transient failure (timeout, 5xx, 429) is tried again with a
 * backoff; a refusal or the last attempt marks the message failed. The
 * payload holds the number and the text, so it is encrypted in the queue.
 */
class SendSmsMessage implements ShouldBeEncrypted, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public function __construct(
        public readonly string $messageId,
        public readonly string $phone,
        public readonly string $body,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(SmsDispatcher $dispatcher): void
    {
        $message = SmsMessage::query()->find($this->messageId);

        if ($message === null || $message->status !== SmsMessage::QUEUED) {
            return;
        }

        try {
            $dispatcher->deliver($message, $this->phone, $this->body);
        } catch (SmsDeliveryFailed $e) {
            if ($e->transient && $this->attempts() < $this->tries) {
                throw $e;
            }

            $dispatcher->fail($message, $e);
        }
    }

    public function failed(Throwable $exception): void
    {
        $message = SmsMessage::query()->find($this->messageId);

        if ($message !== null && $message->status === SmsMessage::QUEUED) {
            app(SmsDispatcher::class)->fail($message, $exception);
        }
    }
}
