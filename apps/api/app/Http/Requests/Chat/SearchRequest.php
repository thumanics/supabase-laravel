<?php

declare(strict_types=1);

namespace App\Http\Requests\Chat;

/**
 * GET /api/chat/users?q= (people picker), GET /api/chat/channels/directory?q=
 * and POST /api/chat/channels/{channel}/read {message_id?}.
 */
class SearchRequest extends ChatRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'q' => ['sometimes', 'nullable', 'string', 'max:80'],
            'message_id' => ['sometimes', 'nullable', 'uuid'],
        ];
    }

    public function term(): string
    {
        return trim((string) $this->validated('q', ''));
    }
}
