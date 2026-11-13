<?php

declare(strict_types=1);

namespace App\Http\Requests\Chat;

/**
 * GET /api/chat/channels/{channel}/messages?before=&after=&thread=&limit=
 *
 * `before` / `after` are message ids (cursor: ids sort like time);
 * `thread` lists the replies of that message instead of the top level.
 */
class ListMessagesRequest extends ChatRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'before' => ['sometimes', 'uuid', 'prohibits:after'],
            'after' => ['sometimes', 'uuid'],
            'thread' => ['sometimes', 'uuid'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.(int) config('chat.messages.max_page_size', 100)],
        ];
    }

    public function limit(): int
    {
        return (int) $this->validated('limit', (int) config('chat.messages.page_size', 50));
    }
}
