<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\Payment;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A payment changed status. Fired after the transaction that changed it has
 * committed, for the application's listeners and, on the private channel
 * `user.{id}` of the payer (the one the notifications use), for a front that
 * waits for the result. Carries no token, no number, no metadata.
 */
class PaymentStatusChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    public bool $afterCommit = true;

    public function __construct(
        public readonly string $paymentId,
        public readonly ?int $userId,
        public readonly string $provider,
        public readonly string $status,
        public readonly string $previousStatus,
        public readonly int $amount,
        public readonly string $currency,
        public readonly ?string $paidAt,
    ) {}

    public static function for(Payment $payment, string $previous): self
    {
        return new self(
            $payment->id,
            $payment->user_id,
            $payment->provider,
            $payment->status,
            $previous,
            $payment->amount,
            $payment->currency,
            $payment->paid_at?->toIso8601String(),
        );
    }

    /**
     * @return list<PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return $this->userId === null ? [] : [new PrivateChannel('user.'.$this->userId)];
    }

    public function broadcastAs(): string
    {
        return 'payment.updated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'id' => $this->paymentId,
            'provider' => $this->provider,
            'status' => $this->status,
            'previous_status' => $this->previousStatus,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'paid_at' => $this->paidAt,
        ];
    }
}
