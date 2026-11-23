<?php

declare(strict_types=1);

namespace App\Http\Requests\Studio;

use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/studio/impersonation {user_id, reason (10-500), minutes?}
 */
class StartImpersonationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return (bool) $this->user()?->hasRole('admin');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
            'minutes' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:'.(int) config('impersonation.max_minutes', 60)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.required' => __('validation.required', ['attribute' => 'reason']),
        ];
    }
}
