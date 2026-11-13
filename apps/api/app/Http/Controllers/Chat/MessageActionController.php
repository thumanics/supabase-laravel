<?php

declare(strict_types=1);

namespace App\Http\Controllers\Chat;

use App\Http\Controllers\Controller;
use App\Http\Requests\Chat\ChatRequest;
use App\Http\Requests\Chat\ReactionRequest;
use App\Http\Requests\Chat\SearchMessagesRequest;
use App\Http\Resources\Chat\MessageResource;
use App\Models\Chat\Channel;
use App\Models\Chat\Message;
use App\Models\Chat\Reaction;
use App\Services\Chat\ChatAccess;
use App\Services\Chat\ChatProfiles;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\ValidationException;

/**
 * What members do with existing messages: react with an emoji, pin, list
 * the pinned messages of a channel, search.
 *
 * - a reaction is toggled by its author; the database rebuilds the
 *   `reactions` of the message, which is what clients read and receive;
 * - owners and moderators pin and unpin; in a direct conversation each
 *   account pins its own messages;
 * - the search only ever reaches messages the caller may read: the row
 *   policies filter it, here as everywhere.
 */
class MessageActionController extends Controller
{
    public function __construct(
        private readonly ChatAccess $access,
        private readonly ChatProfiles $profiles,
    ) {}

    public function react(ReactionRequest $request, string $message): MessageResource
    {
        $model = $this->access->message($message);
        abort_if($model->isDeleted(), 403, 'This message takes no reaction.');

        $emoji = $request->emoji();
        $mine = Reaction::query()
            ->where('message_id', $model->id)
            ->where('user_id', $request->userId())
            ->where('emoji', $emoji)
            ->first();

        if ($mine !== null) {
            $mine->delete();
        } else {
            $distinct = array_keys($model->reactions ?? []);

            if (! in_array($emoji, $distinct, true) && count($distinct) >= (int) config('chat.reactions.max_per_message', 20)) {
                throw ValidationException::withMessages(['emoji' => __('chat.too_many_reactions')]);
            }

            Reaction::query()->create([
                'message_id' => $model->id,
                'channel_id' => $model->channel_id,
                'user_id' => $request->userId(),
                'emoji' => $emoji,
            ]);
        }

        return $this->one($model->refresh());
    }

    public function pin(ChatRequest $request, string $message): MessageResource
    {
        $model = $this->pinnable($request, $message);

        if ($model->pinned_at === null) {
            $model->forceFill(['pinned_at' => now(), 'pinned_by' => $request->userId()])->save();
        }

        return $this->one($model->refresh());
    }

    public function unpin(ChatRequest $request, string $message): MessageResource
    {
        $model = $this->pinnable($request, $message);

        if ($model->pinned_at !== null) {
            $model->forceFill(['pinned_at' => null, 'pinned_by' => null])->save();
        }

        return $this->one($model->refresh());
    }

    public function pins(ChatRequest $request, string $channel): AnonymousResourceCollection
    {
        $model = $this->access->channel($channel);
        $this->access->member($model, $request->userId());

        return $this->collection(
            Message::query()->where('channel_id', $model->id)->whereNotNull('pinned_at')->orderByDesc('pinned_at')->limit(100)->get(),
        );
    }

    /**
     * Messages whose text contains the term, most recent first, in one
     * channel or in every channel of the caller.
     */
    public function search(SearchMessagesRequest $request): AnonymousResourceCollection
    {
        $channelId = $request->channelId();

        if ($channelId !== null) {
            $this->access->member($this->access->channel($channelId), $request->userId());
        }

        return $this->collection(
            Message::query()
                ->when($channelId !== null, fn ($query) => $query->where('channel_id', $channelId))
                ->whereNull('deleted_at')
                ->whereRaw('strpos(lower(body), lower(?)) > 0', [$request->term()])
                ->orderByDesc('id')
                ->limit((int) config('chat.search.limit', 30))
                ->get(),
        );
    }

    private function pinnable(ChatRequest $request, string $messageId): Message
    {
        $message = $this->access->message($messageId);
        $channel = $this->access->channel($message->channel_id);
        $member = $this->access->member($channel, $request->userId());

        abort_if($message->isDeleted(), 403, 'A deleted message cannot be pinned.');
        abort_unless($member->isStaff() || $this->isOwnDirectMessage($channel, $message, $request->userId()), 403);

        return $message;
    }

    /**
     * A direct conversation has no staff: each account pins its own messages.
     */
    private function isOwnDirectMessage(Channel $channel, Message $message, int $userId): bool
    {
        return $channel->isDirect() && $message->user_id === $userId;
    }

    private function one(Message $message): MessageResource
    {
        $this->profiles->forIds([$message->user_id]);

        return new MessageResource($message);
    }

    /**
     * @param  Collection<int, Message>  $messages
     */
    private function collection(Collection $messages): AnonymousResourceCollection
    {
        $this->profiles->forIds($messages->pluck('user_id'));

        return MessageResource::collection($messages);
    }
}
