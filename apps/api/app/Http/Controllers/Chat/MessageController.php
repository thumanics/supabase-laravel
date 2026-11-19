<?php

declare(strict_types=1);

namespace App\Http\Controllers\Chat;

use App\Actions\Chat\NotifyMentions;
use App\Actions\Chat\ResolveAttachments;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chat\ChatRequest;
use App\Http\Requests\Chat\ListMessagesRequest;
use App\Http\Requests\Chat\SearchRequest;
use App\Http\Requests\Chat\StoreMessageRequest;
use App\Http\Resources\Chat\MessageResource;
use App\Models\Chat\Channel;
use App\Models\Chat\Message;
use App\Models\Chat\Read;
use App\Models\User;
use App\Services\Chat\ChatAccess;
use App\Services\Chat\ChatProfiles;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Messages of a channel: history by pages, sending (text, attachments,
 * mentions), replying in a thread, editing, deleting, and the read marker.
 *
 * History is paged by message id (UUID v7, sorted like time): `before`
 * walks back, `after` catches up. A deleted message stays in the history,
 * emptied by the database.
 */
class MessageController extends Controller
{
    public function __construct(
        private readonly ChatAccess $access,
        private readonly ChatProfiles $profiles,
        private readonly ResolveAttachments $attachments,
        private readonly NotifyMentions $mentions,
    ) {}

    public function index(ListMessagesRequest $request, string $channel): JsonResponse
    {
        $model = $this->access->channel($channel);
        $this->access->member($model, $request->userId());

        $limit = $request->limit();

        $since = $request->changedSince();
        if ($since !== null) {
            return $this->changedSince($model, $since, $request->changedAfter(), $limit);
        }

        // Read BEFORE the page: whatever changes after this point is what a later catch-up must bring.
        $cursor = $request->withCursor() ? $this->cursor($model) : null;

        $after = $request->validated('after');
        $thread = $request->validated('thread');

        $query = Message::query()->where('channel_id', $model->id);
        $thread === null ? $query->whereNull('parent_id') : $query->where('parent_id', strtolower((string) $thread));

        if ($after !== null) {
            $query->where('id', '>', strtolower((string) $after))->orderBy('id');
        } else {
            $query->when($request->validated('before'), fn ($builder, $before) => $builder->where('id', '<', strtolower((string) $before)))
                ->orderByDesc('id');
        }

        $page = $query->limit($limit + 1)->get();
        $hasMore = $page->count() > $limit;
        $messages = $page->take($limit)->sortBy('id')->values();

        $meta = ['has_more' => $hasMore];
        if ($request->withCursor()) {
            $meta['cursor'] = $cursor;
        }

        return $this->collection($messages)->additional(['meta' => $meta])->response();
    }

    /**
     * The newest change of the channel as `{updated_at, id}`, null for an empty one: where a device
     * that has just read the channel starts its next catch-up. Taken from the rows themselves, not
     * from any clock, so no skew between the device, the application and the database matters.
     *
     * @return array{updated_at: string|null, id: string}|null
     */
    private function cursor(Channel $channel): ?array
    {
        $last = Message::query()->where('channel_id', $channel->id)->orderByDesc('updated_at')->orderByDesc('id')->first(['id', 'updated_at']);

        return $last === null ? null : ['updated_at' => $last->updated_at?->toJSON(), 'id' => $last->id];
    }

    /**
     * What a device that was away missed in this channel: the messages (replies
     * included) written or changed after the point it reached, in the order of
     * their last change, under the caller's row policies like any other read.
     */
    private function changedSince(Channel $channel, Carbon $since, ?string $afterId, int $limit): JsonResponse
    {
        // Bound with its offset: a bare date-time would be read in the database session's own time zone.
        $instant = $since->format('Y-m-d H:i:s.uP');

        $query = Message::query()->where('channel_id', $channel->id)
            ->where(function ($builder) use ($instant, $afterId): void {
                $builder->where('updated_at', '>', $instant);
                if ($afterId !== null) {
                    $builder->orWhere(fn ($tie) => $tie->where('updated_at', '=', $instant)->where('id', '>', $afterId));
                }
            })
            ->orderBy('updated_at')->orderBy('id');

        $page = $query->limit($limit + 1)->get();
        $hasMore = $page->count() > $limit;

        return $this->collection($page->take($limit)->values())->additional(['meta' => ['has_more' => $hasMore]])->response();
    }

    public function store(StoreMessageRequest $request, string $channel): JsonResponse
    {
        $model = $this->access->channel($channel);
        $this->access->member($model, $request->userId());

        $clientId = $request->clientId();

        if ($clientId !== null && ($known = $this->replay($model, $request->userId(), $clientId)) !== null) {
            return $this->one($known)->response()->setStatusCode(200);
        }

        $parentId = $request->parentId();

        if ($parentId !== null && ! $this->isThreadRoot($model, $parentId)) {
            throw ValidationException::withMessages(['parent_id' => __('chat.no_reply')]);
        }

        $replyToId = $request->replyToId();

        if ($replyToId !== null && ! $this->isQuotable($model, $replyToId)) {
            throw ValidationException::withMessages(['reply_to_id' => __('chat.no_reply')]);
        }

        /** @var User $author */
        $author = $request->user();
        $mentioned = $this->mentions->members($model, $author->id, $request->mentions() ?? []);

        $message = new Message([
            'channel_id' => $model->id,
            'user_id' => $author->id,
            'parent_id' => $parentId,
            'reply_to_id' => $replyToId,
            'body' => $request->body(),
            'attachments' => $this->attachments->handle($model, $author, $request->attachments()),
            'mentions' => $mentioned,
        ]);

        if ($clientId !== null) {
            $message->client_id = $clientId;

            try {
                // A savepoint: a refused insert must not abort the request's transaction.
                DB::transaction(fn () => $message->save());
            } catch (UniqueConstraintViolationException) {
                // The same client id again: two sends racing, or a replay after a lost answer.
                $known = $this->replay($model, $author->id, $clientId);

                if ($known === null) {
                    abort(409, __('chat.id_taken'));
                }

                return $this->one($known)->response()->setStatusCode(200);
            }
        } else {
            $message->save();
        }

        $this->mentions->notify($message, $model, $author, $mentioned);

        return $this->one($message->refresh())->response()->setStatusCode(201);
    }

    /**
     * The message this account already wrote under that client id (a replay: the answer was
     * lost), or null when the id is new. The client id is the author's own, so another account's
     * never matches; one used for another channel is refused (409, like any taken id).
     */
    private function replay(Channel $channel, int $userId, string $clientId): ?Message
    {
        $existing = Message::query()->where('user_id', $userId)->where('client_id', $clientId)->first();

        if ($existing === null) {
            return null;
        }

        if ($existing->channel_id !== $channel->id) {
            abort(409, __('chat.id_taken'));
        }

        return $existing;
    }

    public function update(StoreMessageRequest $request, string $message): MessageResource
    {
        $model = $this->access->message($message);

        abort_if($model->isDeleted() || $model->user_id !== $request->userId(), 403, 'Only its author edits a message.');

        /** @var User $author */
        $author = $request->user();
        $changes = ['body' => $request->body(), 'edited_at' => now()];
        $added = [];

        if ($request->mentions() !== null) {
            $channel = $this->access->channel($model->channel_id);
            $changes['mentions'] = $this->mentions->members($channel, $author->id, $request->mentions());
            // Only the accounts this edit adds are told.
            $added = array_values(array_diff($changes['mentions'], $model->mentions));
        }

        $model->forceFill($changes)->save();

        if ($added !== []) {
            $this->mentions->notify($model, $this->access->channel($model->channel_id), $author, $added);
        }

        return $this->one($model->refresh());
    }

    public function destroy(ChatRequest $request, string $message): MessageResource
    {
        $model = $this->access->message($message);

        if (! $model->isDeleted()) {
            $isAuthor = $model->user_id === $request->userId();
            $channel = $this->access->channel($model->channel_id);

            abort_unless($isAuthor || $this->access->member($channel, $request->userId())->isStaff(), 403);

            $model->forceFill(['deleted_at' => now()])->save();
        }

        return $this->one($model->refresh());
    }

    /**
     * Moves the caller's read marker forward, to the given message or to
     * the latest one of the channel. It never moves back.
     */
    public function read(SearchRequest $request, string $channel): JsonResponse
    {
        $model = $this->access->channel($channel);
        $this->access->member($model, $request->userId());

        $messages = Message::query()->where('channel_id', $model->id);
        $given = $request->validated('message_id');
        $target = $given !== null
            ? $messages->whereKey(strtolower((string) $given))->value('id')
            : $messages->orderByDesc('id')->value('id');

        $marker = Read::query()->where('channel_id', $model->id)->where('user_id', $request->userId());
        $current = $marker->value('last_read_message_id');

        if (is_string($target) && ($current === null || strcmp($target, (string) $current) > 0)) {
            Read::query()->upsert(
                [['channel_id' => $model->id, 'user_id' => $request->userId(), 'last_read_message_id' => $target, 'created_at' => now(), 'updated_at' => now()]],
                ['channel_id', 'user_id'],
                ['last_read_message_id', 'updated_at'],
            );
            $current = $target;
        }

        return new JsonResponse(['data' => ['channel_id' => $model->id, 'last_read_message_id' => $current]]);
    }

    /** A message of this channel that still exists may be quoted. */
    private function isQuotable(Channel $channel, string $messageId): bool
    {
        return Message::query()
            ->whereKey($messageId)
            ->where('channel_id', $channel->id)
            ->whereNull('deleted_at')
            ->exists();
    }

    private function isThreadRoot(Channel $channel, string $messageId): bool
    {
        return Message::query()
            ->whereKey($messageId)
            ->where('channel_id', $channel->id)
            ->whereNull('parent_id')
            ->whereNull('deleted_at')
            ->exists();
    }

    private function one(Message $message): MessageResource
    {
        $this->profiles->forIds([$message->user_id]);

        return new MessageResource($message);
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Message>|Collection<int, Message>  $messages
     */
    private function collection(iterable $messages): AnonymousResourceCollection
    {
        $this->profiles->forIds(collect($messages)->pluck('user_id'));

        return MessageResource::collection($messages);
    }
}
