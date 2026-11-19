<?php

declare(strict_types=1);

namespace App\Http\Resources\Chat;

use App\Models\Chat\Message;
use App\Services\Chat\ChatProfiles;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * A message with the name of its author. The body is plain text: clients
 * render it as text, never as HTML. A deleted message keeps its place in
 * the history but carries nothing.
 *
 * @mixin Message
 */
class MessageResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Message $message */
        $message = $this->resource;
        $author = app(ChatProfiles::class)->find($message->user_id);

        return [
            'id' => $message->id,
            'client_id' => $message->client_id,
            'channel_id' => $message->channel_id,
            'user_id' => $message->user_id,
            'author' => $author === null ? null : [
                'id' => $author['id'],
                'first_name' => $author['first_name'],
                'last_name' => $author['last_name'],
            ],
            'parent_id' => $message->parent_id,
            'reply_to_id' => $message->reply_to_id,
            'reply_to' => $this->quoted($message),
            'body' => $message->body,
            'attachments' => $message->attachments,
            'mentions' => $message->mentions,
            'reactions' => (object) ($message->reactions ?? []),
            'reply_count' => (int) $message->reply_count,
            'last_reply_at' => $message->last_reply_at?->toIso8601String(),
            'edited_at' => $message->edited_at?->toIso8601String(),
            'pinned_at' => $message->pinned_at?->toIso8601String(),
            'pinned_by' => $message->pinned_by,
            'deleted_at' => $message->deleted_at?->toIso8601String(),
            'created_at' => $message->created_at?->toIso8601String(),
            // With milliseconds: the cursor of a catch-up (`changed_since`).
            'updated_at' => $message->updated_at?->toJSON(),
        ];
    }

    /**
     * What the answer shows of the message it quotes: who wrote it and the
     * start of its text. Read under the caller's role, like the message.
     *
     * @return array<string, mixed>|null
     */
    private function quoted(Message $message): ?array
    {
        if ($message->reply_to_id === null) {
            return null;
        }

        $quoted = Message::query()->find($message->reply_to_id);

        if (! $quoted instanceof Message) {
            return null;
        }

        $author = app(ChatProfiles::class)->find($quoted->user_id);

        return [
            'id' => $quoted->id,
            'user_id' => $quoted->user_id,
            'author' => $author === null ? null : [
                'id' => $author['id'],
                'first_name' => $author['first_name'],
                'last_name' => $author['last_name'],
            ],
            'body' => $quoted->isDeleted() ? null : Str::limit((string) $quoted->body, 160),
            'has_attachments' => ! $quoted->isDeleted() && $quoted->attachments !== [],
            'deleted' => $quoted->isDeleted(),
        ];
    }
}
