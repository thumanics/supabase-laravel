<?php

declare(strict_types=1);

namespace App\Http\Requests\Chat;

/**
 * GET /api/chat/search?q=&channel=
 */
class SearchMessagesRequest extends ChatRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'q' => ['required', 'string', 'min:'.(int) config('chat.search.min_length', 2), 'max:100'],
            'channel' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('q'))) {
            $this->merge(['q' => trim($this->input('q'))]);
        }
    }

    public function term(): string
    {
        return (string) $this->validated('q');
    }

    public function channelId(): ?string
    {
        $channel = $this->validated('channel');

        return is_string($channel) && $channel !== '' ? strtolower($channel) : null;
    }
}
