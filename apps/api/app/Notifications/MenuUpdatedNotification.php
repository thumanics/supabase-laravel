<?php

declare(strict_types=1);

namespace App\Notifications;

use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Notifications\Messages\BroadcastMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the open sessions that the menu tree changed, so they reload it.
 *
 * Private channel: menu reads are open to every authenticated account
 * (MenuPolicy::viewAny), the subscription is authorized in routes/channels.php.
 * The channel used to be public: anybody holding the public Pusher key
 * received the whole menu tree.
 */
class MenuUpdatedNotification extends Notification
{
    use Dispatchable, InteractsWithQueue, SerializesModels;

    /** Channel name, without the `private-` prefix PrivateChannel adds. */
    public const CHANNEL = 'menus';

    public bool $afterCommit = true;

    public Collection $menus;

    public string $action;

    public int $excludeUserId;

    public function __construct(Collection $menus, string $action = 'updated', int $excludeUserId = 0)
    {
        $this->menus = $menus;
        $this->action = $action;
        $this->excludeUserId = $excludeUserId;
    }

    public function via(object $notifiable): array
    {
        return ['broadcast'];
    }

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(self::CHANNEL);
    }

    public function broadcastAs(): string
    {
        return 'menus.updated';
    }

    public function toBroadcast(User $notifiable): BroadcastMessage
    {
        return new BroadcastMessage([
            'menus' => $this->menus->toArray(),
            'action' => $this->action,
            'exclude_user_id' => $this->excludeUserId,
            'timestamp' => now()->toISOString(),
        ]);
    }
}
