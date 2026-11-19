<?php

declare(strict_types=1);

namespace App\Http\Requests\Chat;

use Illuminate\Support\Carbon;

/**
 * GET /api/chat/channels/{channel}/messages?before=&after=&thread=&limit=
 *
 * `before` / `after` are message ids (cursor: ids sort like time);
 * `thread` lists the replies of that message instead of the top level.
 *
 * `changed_since` (+ `changed_after`, the id of the last message seen at that
 * instant) is the catch-up of a device that was away: every message of the
 * channel, replies included, written OR changed (edited, deleted, reacted,
 * pinned) after that point, oldest change first, paged by (updated_at, id).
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
            'thread' => ['sometimes', 'uuid', 'prohibits:changed_since'],
            'changed_since' => ['sometimes', 'date', 'prohibits:before,after'],
            'changed_after' => ['sometimes', 'uuid'],
            'with_cursor' => ['sometimes', 'boolean'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.(int) config('chat.messages.max_page_size', 100)],
        ];
    }

    /** The instant a catch-up starts from, or null for an ordinary page. */
    public function changedSince(): ?Carbon
    {
        $since = $this->validated('changed_since');

        return is_string($since) ? Carbon::parse($since) : null;
    }

    /** Whether the page also says where a later catch-up starts (an initial fill of a device). */
    public function withCursor(): bool
    {
        return (bool) $this->validated('with_cursor', false);
    }

    public function changedAfter(): ?string
    {
        $after = $this->validated('changed_after');

        return is_string($after) ? strtolower($after) : null;
    }

    public function limit(): int
    {
        return (int) $this->validated('limit', (int) config('chat.messages.page_size', 50));
    }
}
