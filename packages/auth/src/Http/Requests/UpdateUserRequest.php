<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;
use SupabaseLaravel\Auth\Rules\NotPwnedPassword;

/**
 * Body of supabase-js `updateUser({ email?, password?, data?, phone? })`.
 * `nonce` and the PKCE keys it may send are accepted and not used: the
 * proof asked before a new password or address is a recent authentication
 * (POST /auth/v1/reauthenticate), checked by the controller.
 */
class UpdateUserRequest extends FormRequest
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
            'email' => ['sometimes', 'nullable', 'string', 'email', 'max:255'],
            'password' => ['sometimes', 'nullable', 'string', 'max:1024', Password::defaults(), new NotPwnedPassword],
            'data' => ['sometimes', 'nullable', 'array', SignupRequest::metadataSize()],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'nonce' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }
}
