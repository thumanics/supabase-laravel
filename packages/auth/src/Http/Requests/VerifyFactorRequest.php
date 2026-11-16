<?php

namespace SupabaseLaravel\Auth\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class VerifyFactorRequest extends FormRequest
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
            'challenge_id' => ['sometimes', 'nullable', 'uuid'],
            // A `webauthn` factor has no code: the answer of the authenticator
            // (navigator.credentials.create() or .get(), as JSON) stands for it.
            'code' => ['required_without:webauthn', 'nullable', 'string', 'max:16'],
            'webauthn' => ['sometimes', 'array'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.required_without' => 'The code field is required.',
            'challenge_id.uuid' => 'The challenge_id must be a valid identifier.',
        ];
    }
}
