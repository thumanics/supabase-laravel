<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Tells the open sessions that the menu tree changed, so they reload it from
 * GET /api/user-menus (which applies the reader's roles).
 *
 * ONE broadcast per written `menus` row, on one private channel every
 * subscriber shares. It used to be a notification sent to every user, each
 * one carrying the whole menu tree, all on that same channel: N users x M rows
 * identical messages.
 *
 * The payload carries no menu: the channel is shared by every role, and the
 * client refetches its own, filtered, list anyway.
 *
 * Private channel: menu reads are open to every authenticated account
 * (MenuPolicy::viewAny), the subscription is authorized in routes/channels.php.
 */
final class MenuTreeChanged implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets;

    /** Channel name, without the `private-` prefix PrivateChannel adds. */
    public const CHANNEL = 'menus';

    /** Event name the web client listens to (`.menus.updated`). */
    public const NAME = 'menus.updated';

    public readonly string $timestamp;

    /**
     * @param  'created'|'updated'|'deleted'  $action
     * @param  int  $excludeUserId  author of the change (0 when none), whose client already knows
     */
    public function __construct(
        public readonly string $action,
        public readonly int $excludeUserId = 0,
    ) {
        $this->timestamp = now()->toISOString();
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(self::CHANNEL);
    }

    public function broadcastAs(): string
    {
        return self::NAME;
    }

    /**
     * @return array{action: string, exclude_user_id: int, timestamp: string}
     */
    public function broadcastWith(): array
    {
        return [
            'action' => $this->action,
            'exclude_user_id' => $this->excludeUserId,
            'timestamp' => $this->timestamp,
        ];
    }
}
