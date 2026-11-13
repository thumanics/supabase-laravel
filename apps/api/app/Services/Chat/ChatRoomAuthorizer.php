<?php

declare(strict_types=1);

namespace App\Services\Chat;

use App\Models\Chat\Member;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use SupabaseLaravel\Realtime\Authorization\AccountState;
use SupabaseLaravel\Realtime\Authorization\AuthenticatedRoomAuthorizer;
use SupabaseLaravel\Realtime\Contracts\RoomAuthorizer;

/**
 * Who joins the presence rooms of the chat (packages/realtime,
 * `presence-realtime.room.{room}`) and may relay to them:
 *
 * - `chat-{channel id}`: the members of that channel. The room carries the
 *   "is typing" signal and who is looking at the channel right now;
 * - `chat-lobby`: every verified, unblocked account. Its presence list is
 *   the "online" dot of the conversation list.
 *
 * Messages themselves never travel through a room: they are database
 * changes, filtered row by row by the RLS policies (config/realtime.php,
 * publications). Any other room keeps the default rule of the package
 * (closed unless listed in realtime.rooms.open).
 *
 * The membership is read as the connection role: the answer is the same as
 * chat.is_member() for that account, and this runs outside the `rls`
 * middleware (/api/broadcasting/auth, /realtime/v1/broadcast).
 */
class ChatRoomAuthorizer implements RoomAuthorizer
{
    public const LOBBY = 'lobby';

    public function __construct(private readonly AuthenticatedRoomAuthorizer $fallback) {}

    public function join(Authenticatable $user, string $room): array|false
    {
        $prefix = (string) config('chat.room_prefix', 'chat-');

        if ($prefix === '' || ! str_starts_with($room, $prefix)) {
            return $this->fallback->join($user, $room);
        }

        if (! AccountState::isActive($user)) {
            return false;
        }

        $name = substr($room, strlen($prefix));

        if ($name !== self::LOBBY && ! $this->isMember($user, $name)) {
            return false;
        }

        return [
            'id' => $user->getAuthIdentifier(),
            'first_name' => method_exists($user, 'getAttribute') ? $user->getAttribute('first_name') : null,
            'last_name' => method_exists($user, 'getAttribute') ? $user->getAttribute('last_name') : null,
        ];
    }

    private function isMember(Authenticatable $user, string $channelId): bool
    {
        return Str::isUuid($channelId)
            && Member::query()->where('channel_id', $channelId)->where('user_id', $user->getAuthIdentifier())->exists();
    }
}
