<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use SupabaseLaravel\Auth\Support\ServiceRole;

/**
 * Body of supabase-js `auth.admin.updateUserById(id, { email?, phone?,
 * password?, email_confirm?, phone_confirm?, user_metadata?, app_metadata?,
 * ban_duration?, role? })`.
 */
class AdminUpdateUserRequest extends FormRequest
{
    /**
     * An administrator (the route gate checked the role), or the service
     * the gate admitted (ServiceRole).
     */
    public function authorize(): bool
    {
        return $this->user() !== null || ServiceRole::marked($this);
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
        ] + AdminCreateUserRequest::sharedRules();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'role.in' => 'This role cannot be given.',
        ];
    }
}
