<?php

declare(strict_types=1);

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query of GET /auth/v1/verify, the link of an e-mail opened in a browser
 * (GoTrue verifyGet): `token` and `type`, the `email` it was sent to when
 * the link carries it, and where to send the browser (`redirect_to`).
 */
class VerifyRedirectRequest extends FormRequest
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
            'type' => ['required', Rule::in(VerifyTokenRequest::TYPES)],
            'token' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'redirect_to' => ['nullable', 'string', 'max:2048'],
        ];
    }

    public function token(): string
    {
        return (string) $this->query('token');
    }

    public function email(): ?string
    {
        return $this->filled('email') ? (string) $this->query('email') : null;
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
