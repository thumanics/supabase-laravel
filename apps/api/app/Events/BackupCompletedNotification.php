<?php

declare(strict_types=1);

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Outcome of a backup run, pushed to the backup screen.
 *
 * Private channel: only administrators run or follow a backup (the
 * /api/backup routes sit behind `role:admin`), the subscription is authorized
 * in routes/channels.php. The channel used to be public: anybody holding the
 * public Pusher key could follow the backups.
 */
class BackupCompletedNotification implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /** Channel name, without the `private-` prefix PrivateChannel adds. */
    public const CHANNEL = 'global-backup-status';

    public function __construct(
        public string $status, // 'completed' ou 'failed'
        public string $message,
        public ?string $backupIdentifier = null,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(self::CHANNEL);
    }

    /**
     * @return array{status: string, message: string, backup_identifier: ?string}
     */
    public function broadcastWith(): array
    {
        return [
            'status' => $this->status,
            'message' => $this->message,
            'backup_identifier' => $this->backupIdentifier,
        ];
    }
}
