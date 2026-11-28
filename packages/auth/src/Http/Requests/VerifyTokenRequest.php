<?php

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use SupabaseLaravel\Auth\Rules\NotPwnedPassword;

/**
 * Body of supabase-js `verifyOtp`: `{type, token, email}` or
 * `{type, token_hash}` (the token of the link, alone). What else it sends
 * (`options`, `gotrue_meta_security`) is left alone.
 */
class VerifyTokenRequest extends FormRequest
{
    public const TYPES = ['magiclink', 'invite', 'signup', 'recovery', 'email_change', 'email'];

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
            'type' => ['required', Rule::in(self::TYPES)],
            'token' => ['required_without:token_hash', 'nullable', 'string', 'max:255'],
            'token_hash' => ['required_without:token', 'nullable', 'string', 'max:255'],
            'email' => ['required_without:token_hash', 'nullable', 'email', 'max:255'],
            // Invitation only: the password the invited person chooses (the
            // account was created with a random one nobody knows).
            'password' => ['nullable', 'exclude_unless:type,invite', 'string', 'max:255', Password::defaults(), new NotPwnedPassword],
        ];
    }

    /**
     * The token of the link, wherever the client put it.
     */
    public function token(): string
    {
        return (string) ($this->filled('token_hash') ? $this->input('token_hash') : $this->input('token'));
    }

    /**
     * The address the token must belong to; null when the client sent the
     * token alone (`token_hash`).
     */
    public function email(): ?string
    {
        return $this->filled('email') ? (string) $this->input('email') : null;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'type.in' => 'Unsupported verification type.',
            'token.required_without' => 'The token field is required.',
            'token_hash.required_without' => 'The token field is required.',
        ];
    }
}
