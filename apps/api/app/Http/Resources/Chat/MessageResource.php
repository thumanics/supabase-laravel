<?php

declare(strict_types=1);

namespace App\Http\Resources\Chat;

use App\Models\Chat\Message;
use App\Services\Chat\ChatProfiles;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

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
            'channel_id' => $message->channel_id,
            'user_id' => $message->user_id,
            'author' => $author === null ? null : [
                'id' => $author['id'],
                'first_name' => $author['first_name'],
                'last_name' => $author['last_name'],
            ],
            'parent_id' => $message->parent_id,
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
        ];
    }
}
