<?php

declare(strict_types=1);

namespace App\Http\Requests\Chat;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Base of the /api/chat requests: a signed-in account (the route group
 * already demands a verified, unblocked account with its second factor).
 * Who may touch which channel is decided by the controllers through
 * ChatAccess and, underneath, by the row policies.
 */
class ChatRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() instanceof User;
    }

    public function userId(): int
    {
        /** @var User $user */
        $user = $this->user();

        return (int) $user->id;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }
}
