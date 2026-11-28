<?php

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class TokenRequest extends FormRequest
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
        $grant = $this->grantType();

        return match ($grant) {
            'refresh_token' => ['refresh_token' => ['required', 'string', 'max:255']],
            // Checked by the controller, with the answer of GoTrue when one is empty.
            'pkce' => [
                'auth_code' => ['nullable', 'string', 'max:255'],
                'code_verifier' => ['nullable', 'string', 'max:255'],
            ],
            default => [
                'email' => ['required', 'email', 'max:255'],
                'password' => ['required', 'string', 'max:1024'],
                'device_name' => ['sometimes', 'nullable', 'string', 'max:128'],
            ],
        };
    }

    public function grantType(): string
    {
        $grant = (string) ($this->query('grant_type') ?: $this->input('grant_type', 'password'));

        return in_array($grant, ['password', 'refresh_token', 'pkce'], true) ? $grant : 'invalid';
    }

    protected function prepareForValidation(): void
    {
        if ($this->grantType() === 'invalid') {
            abort(response()->json([
                'message' => 'Unsupported grant_type.',
                'code' => 'unsupported_grant_type',
            ], 400));
        }
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'email.required' => 'The email field is required.',
            'password.required' => 'The password field is required.',
            'refresh_token.required' => 'The refresh_token field is required.',
        ];
    }
}
