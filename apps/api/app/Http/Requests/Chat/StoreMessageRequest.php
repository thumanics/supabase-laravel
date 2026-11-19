<?php

declare(strict_types=1);

namespace App\Http\Requests\Chat;

use SupabaseLaravel\Storage\Rules\StorageObjectRef;

/**
 * POST /api/chat/channels/{channel}/messages {id?, body?, parent_id?, reply_to_id?, attachments?, mentions?}
 * PATCH /api/chat/messages/{message} {body, mentions?}
 *
 * The body is stored as written (plain text, line breaks kept) and shown
 * as text by the clients; only the surrounding blank space is dropped. A
 * new message needs a text or at least one attachment.
 *
 * An attachment is a reference `{bucket, path, name?}` to an object the
 * sender uploaded to the chat bucket through /storage/v1: the rule checks,
 * under the sender's own role, that it exists and belongs to them.
 */
class StoreMessageRequest extends ChatRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creating = $this->isMethod('POST');
        $only = $creating ? 'sometimes' : 'prohibited';

        return [
            'id' => [$only, 'nullable', 'uuid', fn (string $attribute, mixed $value, \Closure $fail) => $this->assertClientId($value, $fail)],
            'body' => [$creating ? 'required_without:attachments' : 'required', 'nullable', 'string', 'max:'.(int) config('chat.messages.max_length', 4000)],
            'parent_id' => [$only, 'nullable', 'uuid'],
            'reply_to_id' => [$only, 'nullable', 'uuid'],
            'attachments' => [$only, 'array', 'max:'.(int) config('chat.attachments.max_per_message', 5)],
            'attachments.*' => [
                StorageObjectRef::make()
                    ->inBuckets((string) config('chat.attachments.bucket'))
                    ->maxSize((int) config('chat.attachments.max_size')),
            ],
            'attachments.*.name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mentions' => ['sometimes', 'array', 'max:50'],
            'mentions.*' => ['integer', 'min:1', 'distinct'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('body'))) {
            $this->merge(['body' => trim($this->input('body'))]);
        }
    }

    /**
     * The id a device chose for a message it wrote without a network (a UUID v7, like the
     * server's own): sending it again after a lost answer finds the same message.
     */
    public function clientId(): ?string
    {
        $id = $this->validated('id');

        return is_string($id) && $id !== '' ? strtolower($id) : null;
    }

    /**
     * Ids sort like time (history pages, read markers): a client id must be a v7 whose clock is
     * plausible, so that nobody can place a message at the end of time (and push every read
     * marker past the real messages) or bury it in the far past.
     */
    private function assertClientId(mixed $value, \Closure $fail): void
    {
        if (! is_string($value) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value) !== 1) {
            $fail(__('chat.id_invalid'));

            return;
        }

        $milliseconds = hexdec(substr(str_replace('-', '', $value), 0, 12));
        $now = (int) (microtime(true) * 1000);
        $oldest = $now - (int) config('chat.offline.max_age_days', 45) * 86_400_000;

        if ($milliseconds > $now + 300_000 || $milliseconds < $oldest) {
            $fail(__('chat.id_invalid'));
        }
    }

    public function body(): ?string
    {
        $body = $this->validated('body');

        return is_string($body) && $body !== '' ? $body : null;
    }

    /** The message of the same channel this one answers (quoted above it). */
    public function replyToId(): ?string
    {
        $target = $this->validated('reply_to_id');

        return is_string($target) && $target !== '' ? strtolower($target) : null;
    }

    public function parentId(): ?string
    {
        $parent = $this->validated('parent_id');

        return is_string($parent) && $parent !== '' ? strtolower($parent) : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function attachments(): array
    {
        return array_values((array) $this->validated('attachments', []));
    }

    /**
     * @return list<int>|null null when the request does not carry mentions
     */
    public function mentions(): ?array
    {
        if (! $this->has('mentions')) {
            return null;
        }

        return array_values(array_unique(array_map('intval', (array) $this->validated('mentions', []))));
    }
}
