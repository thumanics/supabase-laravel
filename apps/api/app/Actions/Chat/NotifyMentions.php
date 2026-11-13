<?php

declare(strict_types=1);

namespace App\Actions\Chat;

use App\Models\Chat\Channel;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use App\Models\User;
use App\Notifications\UserSpecificNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use SupabaseLaravel\Rls\RlsManager;

/**
 * Mentions of a message: keeps the mentioned accounts that are members of
 * the channel, and tells each of them once the message is committed.
 *
 * The notification is written after the commit and as the service role:
 * `notifications` only lets an account read its own rows, the sender
 * cannot write somebody else's, and nothing is sent for a rolled back
 * message (same pattern as App\Observers\UserObserver).
 */
class NotifyMentions
{
    public function __construct(private readonly RlsManager $rls) {}

    /**
     * The ids, among those given, of members of the channel other than the
     * author.
     *
     * @param  list<int>  $userIds
     * @return list<int>
     */
    public function members(Channel $channel, int $authorId, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return Member::query()
            ->where('channel_id', $channel->id)
            ->whereIn('user_id', $userIds)
            ->where('user_id', '<>', $authorId)
            ->orderBy('user_id')
            ->pluck('user_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @param  list<int>  $userIds  members to tell (already filtered)
     */
    public function notify(Message $message, Channel $channel, User $author, array $userIds): void
    {
        if ($userIds === []) {
            return;
        }

        $payload = [
            'notification_type' => 'chat',
            'message' => __('chat.mentioned', [
                'name' => trim($author->first_name.' '.$author->last_name),
                'channel' => $channel->isDirect() ? __('chat.direct') : '#'.$channel->name,
            ]).' '.Str::limit((string) $message->body, 80),
            'conversation_id' => $channel->id,
            'message_id' => $message->id,
            'chat_partner_id' => $author->id,
            'chat_partner_name' => $author->first_name,
        ];

        DB::afterCommit(fn () => $this->rls->asService(function () use ($userIds, $payload): void {
            User::query()->whereIn('id', $userIds)->where('is_blocked', false)->get()
                ->each(fn (User $user) => $user->notify(new UserSpecificNotification($user, $payload)));
        }));
    }
}
