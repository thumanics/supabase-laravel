<?php

declare(strict_types=1);

namespace App\Actions\Chat;

use App\Models\Chat\Channel;
use App\Models\Chat\Member;
use App\Models\Chat\Message;
use App\Services\Chat\ChatProfiles;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Query\JoinClause;

/**
 * The channels of an account as the conversation list shows them: role,
 * number of members, unread messages, last message and, for a direct
 * conversation, the other account. Also the directory of the public
 * channels the account has not joined.
 *
 * Unread = top-level messages written by somebody else after the read
 * marker (chat_reads), which starts at the latest message when the
 * membership is created.
 */
class SummarizeChannels
{
    private const NO_MESSAGE = '00000000-0000-0000-0000-000000000000';

    public function __construct(private readonly ChatProfiles $profiles) {}

    /**
     * @return Collection<int, Channel>
     */
    public function forUser(int $userId, ?string $onlyChannelId = null): Collection
    {
        $channels = $this->counted(Channel::query())
            ->join('chat_members as me', function (JoinClause $join) use ($userId): void {
                $join->on('me.channel_id', '=', 'chat_channels.id')->where('me.user_id', '=', $userId);
            })
            ->when($onlyChannelId !== null, fn (Builder $query) => $query->where('chat_channels.id', $onlyChannelId))
            ->addSelect('me.role as my_role')
            ->selectSub($this->unread($userId), 'unread_count')
            ->orderByRaw('coalesce(chat_channels.last_message_at, chat_channels.created_at) desc')
            ->orderBy('chat_channels.id')
            ->get();

        $this->attachLastMessages($channels);
        $this->attachPeers($channels, $userId);

        return $channels;
    }

    public function one(Channel $channel, int $userId): Channel
    {
        return $this->forUser($userId, $channel->id)->first()
            ?? $this->counted(Channel::query())->whereKey($channel->id)->firstOrFail();
    }

    /**
     * Public channels the account is not a member of, by name.
     *
     * @return Collection<int, Channel>
     */
    public function directory(int $userId, string $term = '', int $limit = 50): Collection
    {
        return $this->counted(Channel::query())
            ->where('chat_channels.type', Channel::TYPE_PUBLIC)
            ->whereNotExists(function ($query) use ($userId): void {
                $query->selectRaw('1')->from('chat_members as mine')
                    ->whereColumn('mine.channel_id', 'chat_channels.id')
                    ->where('mine.user_id', $userId);
            })
            ->when($term !== '', fn (Builder $query) => $query->whereRaw('strpos(lower(chat_channels.name), lower(?)) > 0', [$term]))
            ->orderBy('chat_channels.name')
            ->limit($limit)
            ->get();
    }

    /**
     * @param  Builder<Channel>  $query
     * @return Builder<Channel>
     */
    private function counted(Builder $query): Builder
    {
        return $query->select('chat_channels.*')->selectSub(
            Member::query()->selectRaw('count(*)')->whereColumn('chat_members.channel_id', 'chat_channels.id'),
            'member_count',
        );
    }

    /**
     * @return Builder<Message>
     */
    private function unread(int $userId): Builder
    {
        return Message::query()->from('chat_messages as m')
            ->selectRaw('count(*)')
            ->whereColumn('m.channel_id', 'chat_channels.id')
            ->whereNull('m.parent_id')
            ->whereNull('m.deleted_at')
            ->where(fn (Builder $query) => $query->whereNull('m.user_id')->orWhere('m.user_id', '<>', $userId))
            ->whereRaw(
                'm.id > coalesce((select r.last_read_message_id from chat_reads r where r.channel_id = chat_channels.id and r.user_id = ?), ?::uuid)',
                [$userId, self::NO_MESSAGE],
            );
    }

    /**
     * @param  Collection<int, Channel>  $channels
     */
    private function attachLastMessages(Collection $channels): void
    {
        if ($channels->isEmpty()) {
            return;
        }

        $latest = Message::query()
            ->selectRaw('distinct on (channel_id) id, channel_id, user_id, body, attachments, deleted_at, created_at')
            ->whereIn('channel_id', $channels->modelKeys())
            ->whereNull('parent_id')
            ->orderBy('channel_id')
            ->orderByDesc('id')
            ->get()
            ->keyBy('channel_id');

        $this->profiles->forIds($latest->pluck('user_id'));

        foreach ($channels as $channel) {
            $channel->setRelation('lastMessage', $latest->get($channel->id));
        }
    }

    /**
     * @param  Collection<int, Channel>  $channels
     */
    private function attachPeers(Collection $channels, int $userId): void
    {
        $direct = $channels->filter(fn (Channel $channel): bool => $channel->isDirect());

        if ($direct->isEmpty()) {
            return;
        }

        $peers = Member::query()
            ->whereIn('channel_id', $direct->modelKeys())
            ->where('user_id', '<>', $userId)
            ->pluck('user_id', 'channel_id');

        $profiles = $this->profiles->forIds($peers->values());

        foreach ($direct as $channel) {
            $channel->setRelation('peer', $profiles[(int) $peers->get($channel->id)] ?? null);
        }
    }
}
