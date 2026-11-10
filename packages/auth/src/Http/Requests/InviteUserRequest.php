<?php

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class InviteUserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'email', 'max:255'],
            'role' => ['nullable', 'string', Rule::in((array) config('supabase-auth.invite.allowed_roles', []))],
            'first_name' => ['nullable', 'string', 'max:50'],
            'last_name' => ['nullable', 'string', 'max:50'],
        ];
    }

    /**
     * @return array{role?: string|null, first_name?: string|null, last_name?: string|null}
     */
    public function attributesToInvite(): array
    {
        return [
            'role' => $this->filled('role') ? (string) $this->input('role') : null,
            'first_name' => $this->filled('first_name') ? (string) $this->input('first_name') : null,
            'last_name' => $this->filled('last_name') ? (string) $this->input('last_name') : null,
        ];
    }
}
