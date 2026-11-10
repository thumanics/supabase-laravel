<?php

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use SupabaseLaravel\Auth\Rules\NotPwnedPassword;

class VerifyTokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(['magiclink', 'invite'])],
            'token' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255'],
            // Invitation only: the password the invited person chooses (the
            // account was created with a random one nobody knows).
            'password' => ['nullable', 'exclude_unless:type,invite', 'string', 'max:255', Password::defaults(), new NotPwnedPassword],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'type.in' => 'Unsupported verification type.',
            'token.required' => 'The token field is required.',
        ];
    }
}
