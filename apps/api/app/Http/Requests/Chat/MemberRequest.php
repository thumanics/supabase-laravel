<?php

declare(strict_types=1);

namespace App\Http\Requests\Chat;

use App\Models\Chat\Member;
use Illuminate\Validation\Rule;

/**
 * POST /api/chat/channels/{channel}/members {user_ids}
 * PATCH /api/chat/channels/{channel}/members/{user} {role}
 * POST /api/chat/direct {user_id}
 */
class MemberRequest extends ChatRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->routeIs('chat.direct')) {
            return ['user_id' => ['required', 'integer', 'min:1', Rule::notIn([$this->userId()])]];
        }

        if ($this->isMethod('PATCH')) {
            return ['role' => ['required', Rule::in(Member::ROLES)]];
        }

        return [
            'user_ids' => ['required', 'array', 'min:1', 'max:'.(int) config('chat.channels.max_invites', 50)],
            'user_ids.*' => ['integer', 'min:1', 'distinct'],
        ];
    }

    /**
     * @return list<int>
     */
    public function userIds(): array
    {
        return array_values(array_map('intval', (array) $this->validated('user_ids', [])));
    }
}
