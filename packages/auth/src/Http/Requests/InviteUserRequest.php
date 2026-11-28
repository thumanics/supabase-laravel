<?php

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use SupabaseLaravel\Auth\Support\ServiceRole;

class InviteUserRequest extends FormRequest
{
    /**
     * An administrator (the route gate checked the role), or the service
     * the gate admitted (ServiceRole).
     */
    public function authorize(): bool
    {
        return $this->user() !== null || ServiceRole::marked($this);
    }

    /**
     * Addresses are compared without their case: `Ada@Example.com` is the
     * account `ada@example.com`, never a second one.
     */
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
